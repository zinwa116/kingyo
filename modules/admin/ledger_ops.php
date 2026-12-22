<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bank/ledger_helper.php';
require_once MODULES_DIR . '/admin/daily_close_ops.php';
require_once MODULES_DIR . '/admin/disburse_ops.php';

#[\NoDiscard]
function admin_execute_supply(PDO $pdo, string $mode, int $amount): string
{
    $env = core_load_env();
    $bankCode = core_get_bank_code($env);
    $unit = core_get_currency_unit($env);

    if (!in_array($mode, ['add', 'sub'], true) || $amount <= 0 || $amount > 1000000000000) {
        return '操作種別または金額（1〜1兆' . $unit . '）が正しくありません。';
    }
    if ($mode === 'add' && !core_is_central_bank($env)) {
        return '中央銀行加盟中（銀行コード ' . $bankCode . '）のため、通貨の新規追加発行はできません。';
    }

    try {
        $pdo->beginTransaction();

        $sqlLock = 'SELECT id FROM accounts WHERE id IN (0, 1) ORDER BY id ASC FOR UPDATE';
        $lockStmt = $pdo->prepare($sqlLock);
        $lockStmt->execute();
        if (count($lockStmt->fetchAll(PDO::FETCH_ASSOC)) < 2) {
            $pdo->rollBack();
            return '発券勘定または中央発券金庫が見つかりません。';
        }

        $bDate = bank_resolve_business_date($pdo);

        $sqlBal = "SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id = 1 AND subject_code = '2010'";
        $balStmt = $pdo->prepare($sqlBal);
        $balStmt->execute();
        if ($mode === 'sub' && (int)$balStmt->fetchColumn() < $amount) {
            $pdo->rollBack();
            return '中央発券金庫の保有残高を超える回収はできません。';
        }

        $hex = bin2hex(random_bytes(16));
        $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
        $memoText = '通貨追加発行';
        if ($mode === 'sub') {
            $memoText = '通貨回収減額';
        }

        $sqlGrp = <<<SQL
INSERT INTO tx_groups (tx_uuid, idempotency_key, reversal_of_tx_group_id, business_date, tx_type, channel_code, memo, created_at)
VALUES (:u, :i, NULL, :bd, :tt, :ch, :m, NOW(6))
SQL;
        $insGrp = $pdo->prepare($sqlGrp);
        $insGrp->execute([
            ':u'  => $uuid,
            ':i'  => 'sup_' . $hex,
            ':bd' => $bDate,
            ':tt' => 'ISSUANCE',
            ':ch' => 'ADMIN_SUPPLY',
            ':m'  => $memoText,
        ]);
        $gid = (int)$pdo->lastInsertId();

        $sqlIns = <<<SQL
INSERT INTO ledger_entries (tx_group_id, subject_code, account_id, counterparty_id, counterparty_bank_code, currency_code, original_amount, exchange_rate, debit_amount, credit_amount, created_at)
VALUES (:g, :s, :a, :cp, :bc, :cu, :or, :rt, :db, :cr, NOW(6))
SQL;
        $ins = $pdo->prepare($sqlIns);
        $orig = sprintf('%d.0000', $amount);

        if ($mode === 'sub') {
            $debitSubject = '2010';
            $debitAcc = 1;
            $creditSubject = '1010';
            $creditAcc = 0;
        } else {
            $debitSubject = '1010';
            $debitAcc = 0;
            $creditSubject = '2010';
            $creditAcc = 1;
        }

        $ins->execute([
            ':g' => $gid, ':s' => $debitSubject, ':a' => $debitAcc, ':cp' => $creditAcc, ':bc' => $bankCode,
            ':cu' => 'JPY', ':or' => $orig, ':rt' => '1.000000', ':db' => $amount, ':cr' => 0,
        ]);
        $ins->execute([
            ':g' => $gid, ':s' => $creditSubject, ':a' => $creditAcc, ':cp' => $debitAcc, ':bc' => $bankCode,
            ':cu' => 'JPY', ':or' => $orig, ':rt' => '1.000000', ':db' => 0, ':cr' => $amount,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return '通貨供給量の変更中にエラーが発生しました。';
    }
    return '';
}
