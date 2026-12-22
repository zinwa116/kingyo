<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bank/ledger_helper.php';

#[\NoDiscard]
function admin_execute_disburse(PDO $pdo, int $toId, int $amount, string $memo, int $actorId): string
{
    $settings = core_load_settings(false);
    $unit = core_get_currency_unit($settings);
    $bankCode = core_get_bank_code($settings);
    $cleanMemo = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $memo));

    if ($toId <= 1 || $amount <= 0 || $amount > 1000000000000) {
        return '配布先口座番号（2以上）と金額（1〜1兆' . $unit . '）を正しく入力してください。';
    }
    if (mb_strlen($cleanMemo, 'UTF-8') > 100) {
        return '摘要（メモ）は100文字以内で入力してください。';
    }

    try {
        $pdo->beginTransaction();

        $lockIds = [0, 1, $toId];
        sort($lockIds, SORT_NUMERIC);
        $sqlLock = 'SELECT id, nickname, status FROM accounts WHERE id = :id FOR UPDATE';
        $lockStmt = $pdo->prepare($sqlLock);
        $accounts = [];
        foreach ($lockIds as $lid) {
            $lockStmt->execute([':id' => $lid]);
            $accounts[$lid] = $lockStmt->fetch(PDO::FETCH_ASSOC);
        }

        $vaultAcc = $accounts[1] ?? false;
        $toAcc = $accounts[$toId] ?? false;
        if ($vaultAcc === false) {
            $pdo->rollBack();
            return '中央発券金庫が見つかりません。';
        }
        if ($toAcc === false || (string)$toAcc['status'] !== 'active') {
            $pdo->rollBack();
            return '配布先の口座が存在しないか、現在有効（active）ではありません。';
        }

        $sqlBal = "SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id = 1 AND subject_code = '2010'";
        $balStmt = $pdo->prepare($sqlBal);
        $balStmt->execute();
        if ((int)$balStmt->fetchColumn() < $amount) {
            $pdo->rollBack();
            return '中央発券金庫の保有残高が不足しています。';
        }

        $idem = 'disb_' . bin2hex(random_bytes(16));
        bank_record_transfer_entries($pdo, 1, $toId, $amount, 0, $cleanMemo, 'ADMIN_DISBURSE', $idem, $bankCode);

        $prevHash = str_repeat('0', 64);
        $prevStmt = $pdo->query('SELECT record_hash FROM audit_logs ORDER BY id DESC LIMIT 1 FOR UPDATE');
        if ($prevStmt !== false) {
            $prevRow = $prevStmt->fetch(PDO::FETCH_ASSOC);
            if ($prevRow !== false) {
                $prevHash = (string)$prevRow['record_hash'];
            }
        }

        $nowVal = date('Y-m-d H:i:s') . '.000000';
        $nowStmt = $pdo->query("SELECT DATE_FORMAT(NOW(6), '%Y-%m-%d %H:%i:%s.%f')");
        if ($nowStmt !== false) {
            $nowVal = (string)$nowStmt->fetchColumn();
        }

        $payload = json_encode(['from_vault_id' => 1, 'to_account_id' => $toId, 'amount_yen' => $amount, 'memo' => $cleanMemo], JSON_THROW_ON_ERROR);
        $recHash = hash('sha256', $prevHash . '|ADMIN_DISBURSE|' . $payload . '|' . $nowVal);
        $sqlAud = <<<SQL
INSERT INTO audit_logs (actor_account_id, action_type, payload_json, prev_hash, record_hash, created_at)
VALUES (:act, :type, :pay, :prev, :rec, :at)
SQL;
        $pdo->prepare($sqlAud)->execute([
            ':act'  => $actorId,
            ':type' => 'ADMIN_DISBURSE',
            ':pay'  => $payload,
            ':prev' => $prevHash,
            ':rec'  => $recHash,
            ':at'   => $nowVal,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return '窓口配布処理中にシステムエラーが発生しました。';
    }

    return '';
}
