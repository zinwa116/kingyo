<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function admin_execute_daily_closing(PDO $pdo, string $businessDate, int $actorId): string
{
    $jstZone = timezone_open('Asia/Tokyo');
    $jstObj = false;
    if ($jstZone !== false) {
        $jstObj = date_create_immutable('now', $jstZone);
    }
    $todayJst = date('Y-m-d');
    if ($jstObj !== false) {
        $todayJst = $jstObj->format('Y-m-d');
    }

    $prevHash = str_repeat('0', 64);
    $issuance = 0;
    $deposit = 0;
    $netRev = 0;

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate) !== 1 || $businessDate > $todayJst) {
        return '勘定日が不正、または未来の日付は日次締めできません。';
    }

    try {
        $pdo->beginTransaction();

        $sysLockStmt = $pdo->prepare('SELECT id FROM accounts WHERE id = 0 FOR UPDATE');
        $sysLockStmt->execute();
        if ($sysLockStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return 'システム勘定が見つかりません。';
        }

        $sqlPrev = 'SELECT business_date, closing_hash FROM daily_closings ORDER BY business_date DESC LIMIT 1 FOR UPDATE';
        $prevStmt = $pdo->query($sqlPrev);
        $prevRow = false;
        if ($prevStmt !== false) {
            $prevRow = $prevStmt->fetch(PDO::FETCH_ASSOC);
        }

        if ($prevRow !== false) {
            if ($businessDate <= (string)$prevRow['business_date']) {
                $pdo->rollBack();
                return 'すでに締め確定済みの日付、または過去日への遡及締めはできません。';
            }
            $prevHash = (string)$prevRow['closing_hash'];
        }

        $sqlDay = <<<SQL
SELECT CAST(COALESCE(SUM(l.debit_amount), 0) AS SIGNED) AS db, CAST(COALESCE(SUM(l.credit_amount), 0) AS SIGNED) AS cr
FROM ledger_entries l
INNER JOIN tx_groups g ON l.tx_group_id = g.id
WHERE g.business_date = :bd
SQL;
        $dayStmt = $pdo->prepare($sqlDay);
        $dayStmt->execute([':bd' => $businessDate]);
        $day = $dayStmt->fetch(PDO::FETCH_ASSOC);
        $dayDb = (int)($day['db'] ?? 0);
        $dayCr = (int)($day['cr'] ?? 0);

        if ($dayDb !== $dayCr) {
            $pdo->rollBack();
            return '日次検算エラー：当日の借方合計と貸方合計が一致しません。';
        }

        $sqlTot = <<<SQL
SELECT l.subject_code, s.category, CAST(COALESCE(SUM(l.debit_amount), 0) AS SIGNED) AS db, CAST(COALESCE(SUM(l.credit_amount), 0) AS SIGNED) AS cr
FROM ledger_entries l
INNER JOIN tx_groups g ON l.tx_group_id = g.id
INNER JOIN account_subjects s ON l.subject_code = s.subject_code
WHERE g.business_date <= :bd
GROUP BY l.subject_code, s.category
SQL;
        $totStmt = $pdo->prepare($sqlTot);
        $totStmt->execute([':bd' => $businessDate]);

        foreach ($totStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $code = (string)$row['subject_code'];
            $cat = (string)$row['category'];
            $db = (int)$row['db'];
            $cr = (int)$row['cr'];

            if ($code === '1010') {
                $issuance = $db - $cr;
            } elseif ($code === '2010') {
                $deposit = $cr - $db;
            } elseif ($cat === 'revenue') {
                $netRev += ($cr - $db);
            } elseif ($cat === 'expense') {
                $netRev -= ($db - $cr);
            }
        }

        if ($issuance !== ($deposit + $netRev)) {
            $pdo->rollBack();
            return '勘定系恒等式エラー：発券高累計と総預金残高・純収益累計が一致しません。';
        }

        $cHash = hash('sha256', $prevHash . '|' . $businessDate . '|' . $dayDb . '|' . $deposit . '|' . $issuance . '|' . $netRev . '|' . $actorId);
        $sqlIns = <<<SQL
INSERT INTO daily_closings (business_date, total_debit_yen, total_credit_yen, total_deposit_yen, total_issuance_yen, total_fee_revenue_yen, closed_by_account_id, prev_hash, closing_hash, closed_at)
VALUES (:bd, :db, :cr, :dep, :iss, :fee, :act, :ph, :ch, NOW(6))
SQL;
        $ins = $pdo->prepare($sqlIns);
        $ins->execute([
            ':bd'  => $businessDate,
            ':db'  => $dayDb,
            ':cr'  => $dayCr,
            ':dep' => $deposit,
            ':iss' => $issuance,
            ':fee' => $netRev,
            ':act' => $actorId,
            ':ph'  => $prevHash,
            ':ch'  => $cHash,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return '日次締め確定処理中にエラーが発生しました。';
    }
    return '';
}
