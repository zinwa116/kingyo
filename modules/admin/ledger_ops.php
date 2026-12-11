<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/env.php';
require_once MODULES_DIR . '/bank/ledger_helper.php';

#[\NoDiscard]
function admin_execute_supply(PDO $pdo, string $mode, int $amount): string
{
    $env = [];
    $bankCode = '0001';
    $bDate = '';
    $hex = '';
    $uuid = '';
    $gid = 0;

    if (!in_array($mode, ['add', 'sub'], true) || $amount <= 0 || $amount > 1000000000000) {
        return '操作種別または金額（1〜1兆円）が正しくありません。';
    }
    $env = core_load_env(ROOT_DIR . '/.env');
    $bankCode = isset($env['BANK_CODE']) && is_string($env['BANK_CODE']) && $env['BANK_CODE'] !== '' ? $env['BANK_CODE'] : '0001';
    $bDate = bank_resolve_business_date($pdo);

    try {
        $pdo->beginTransaction();
        $sqlLock = 'SELECT id FROM accounts WHERE id IN (0, 1) ORDER BY id ASC FOR UPDATE';
        $lockStmt = $pdo->prepare($sqlLock);
        $lockStmt->execute();
        if (count($lockStmt->fetchAll(PDO::FETCH_ASSOC)) < 2) {
            $pdo->rollBack();
            return '発券勘定または頭取口座が見つかりません。';
        }
        $sqlBal = "SELECT COALESCE(SUM(credit_amount), 0) - COALESCE(SUM(debit_amount), 0) FROM ledger_entries WHERE account_id = 1 AND subject_code = '2010'";
        $balStmt = $pdo->prepare($sqlBal);
        $balStmt->execute();
        if ($mode === 'sub' && (int)$balStmt->fetchColumn() < $amount) {
            $pdo->rollBack();
            return '頭取の保有残高を超える回収はできません。';
        }

        $hex = bin2hex(random_bytes(16));
        $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
        $sqlGrp = 'INSERT INTO tx_groups (tx_uuid, idempotency_key, reversal_of_tx_group_id, business_date, tx_type, channel_code, memo, created_at) VALUES (:u, :i, NULL, :bd, :tt, :ch, :m, NOW(6))';
        $insGrp = $pdo->prepare($sqlGrp);
        $insGrp->execute([':u' => $uuid, ':i' => 'sup_' . $hex, ':bd' => $bDate, ':tt' => 'ISSUANCE', ':ch' => 'ADMIN_SUPPLY', ':m' => ($mode === 'sub') ? '通貨回収減額' : '通貨追加発行']);
        $gid = (int)$pdo->lastInsertId();

        $sqlIns = 'INSERT INTO ledger_entries (tx_group_id, subject_code, account_id, counterparty_id, counterparty_bank_code, currency_code, original_amount, exchange_rate, debit_amount, credit_amount, created_at) VALUES (:g, :s, :a, :cp, :bc, :cu, :or, :rt, :db, :cr, NOW(6))';
        $ins = $pdo->prepare($sqlIns);
        $orig = number_format($amount, 4, '.', '');
        $ins->execute([':g' => $gid, ':s' => ($mode === 'sub') ? '2010' : '1010', ':a' => ($mode === 'sub') ? 1 : 0, ':cp' => ($mode === 'sub') ? 0 : 1, ':bc' => $bankCode, ':cu' => 'JPY', ':or' => $orig, ':rt' => '1.000000', ':db' => $amount, ':cr' => 0]);
        $ins->execute([':g' => $gid, ':s' => ($mode === 'sub') ? '1010' : '2010', ':a' => ($mode === 'sub') ? 0 : 1, ':cp' => ($mode === 'sub') ? 1 : 0, ':bc' => $bankCode, ':cu' => 'JPY', ':or' => $orig, ':rt' => '1.000000', ':db' => 0, ':cr' => $amount]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        return '通貨供給量の変更中にエラーが発生しました。';
    }
    return '';
}

#[\NoDiscard]
function admin_execute_daily_closing(PDO $pdo, string $businessDate, int $actorId): string
{
    $jstObj = date_create_immutable('now', timezone_open('Asia/Tokyo'));
    $todayJst = $jstObj !== false ? $jstObj->format('Y-m-d') : date('Y-m-d');
    $prevHash = str_repeat('0', 64);
    $issuance = 0;
    $deposit = 0;
    $feeRev = 0;

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate) !== 1 || $businessDate > $todayJst) {
        return '勘定日が不正、または未来の日付は日次締めできません。';
    }
    try {
        $pdo->beginTransaction();
        $sqlPrev = 'SELECT business_date, closing_hash FROM daily_closings ORDER BY business_date DESC LIMIT 1 FOR UPDATE';
        $prevStmt = $pdo->query($sqlPrev);
        $prevRow = ($prevStmt !== false) ? $prevStmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($prevRow !== false) {
            if ($businessDate <= (string)$prevRow['business_date']) {
                $pdo->rollBack();
                return 'すでに締め確定済みの日付、または過去日への遡及締めはできません。';
            }
            $prevHash = (string)$prevRow['closing_hash'];
        }

        $sqlDay = 'SELECT COALESCE(SUM(l.debit_amount), 0) AS db, COALESCE(SUM(l.credit_amount), 0) AS cr FROM ledger_entries l INNER JOIN tx_groups g ON l.tx_group_id = g.id WHERE g.business_date = :bd';
        $dayStmt = $pdo->prepare($sqlDay);
        $dayStmt->execute([':bd' => $businessDate]);
        $day = $dayStmt->fetch(PDO::FETCH_ASSOC);
        $dayDb = (int)($day['db'] ?? 0);
        $dayCr = (int)($day['cr'] ?? 0);
        if ($dayDb !== $dayCr) { $pdo->rollBack(); return '日次検算エラー：当日の借方合計と貸方合計が一致しません。'; }

        $sqlTot = 'SELECT subject_code, COALESCE(SUM(debit_amount), 0) AS db, COALESCE(SUM(credit_amount), 0) AS cr FROM ledger_entries l INNER JOIN tx_groups g ON l.tx_group_id = g.id WHERE g.business_date <= :bd GROUP BY subject_code';
        $totStmt = $pdo->prepare($sqlTot);
        $totStmt->execute([':bd' => $businessDate]);
        foreach ($totStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['subject_code'] === '1010') { $issuance = (int)$row['db'] - (int)$row['cr']; }
            elseif ($row['subject_code'] === '2010') { $deposit = (int)$row['cr'] - (int)$row['db']; }
            elseif ($row['subject_code'] === '4010') { $feeRev = (int)$row['cr'] - (int)$row['db']; }
        }
        if ($deposit !== ($issuance + $feeRev)) { $pdo->rollBack(); return '勘定系恒等式エラー：総預金残高と発券・手数料累計が一致しません。'; }

        $cHash = hash('sha256', $prevHash . '|' . $businessDate . '|' . $dayDb . '|' . $deposit . '|' . $issuance . '|' . $feeRev);
        $sqlIns = 'INSERT INTO daily_closings (business_date, total_debit_yen, total_credit_yen, total_deposit_yen, total_issuance_yen, total_fee_revenue_yen, closed_by_account_id, prev_hash, closing_hash, closed_at) VALUES (:bd, :db, :cr, :dep, :iss, :fee, :act, :ph, :ch, NOW(6))';
        $ins = $pdo->prepare($sqlIns);
        $ins->execute([':bd' => $businessDate, ':db' => $dayDb, ':cr' => $dayCr, ':dep' => $deposit, ':iss' => $issuance, ':fee' => $feeRev, ':act' => $actorId, ':ph' => $prevHash, ':ch' => $cHash]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        return '日次締め確定処理中にエラーが発生しました。';
    }
    return '';
}
