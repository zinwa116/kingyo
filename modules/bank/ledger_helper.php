<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/env.php';

function bank_resolve_business_date(PDO $pdo): string
{
    $jstObj = date_create_immutable('now', timezone_open('Asia/Tokyo'));
    $bDate = $jstObj !== false ? $jstObj->format('Y-m-d') : date('Y-m-d');
    try {
        $sql = 'SELECT 1 FROM daily_closings WHERE business_date = :bdate LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':bdate' => $bDate]);
        if ($stmt->fetchColumn() !== false && $jstObj !== false) {
            $bDate = $jstObj->modify('+1 day')->format('Y-m-d');
        }
    } catch (Throwable $e) {
    }
    return $bDate;
}

function bank_record_transfer_entries(
    PDO $pdo,
    int $fromId,
    int $toId,
    int $amount,
    int $fee,
    string $memo,
    string $channelCode,
    string $idempotencyKey,
    string $bankCode = ''
): void {
    $env = [];
    $businessDate = '';
    $bytes = '';
    $hex = '';
    $txUuid = '';
    $txGroupId = 0;
    $totalOut = 0;

    if ($bankCode === '') {
        $env = core_load_env(ROOT_DIR . '/.env');
        $bankCode = isset($env['BANK_CODE']) && is_string($env['BANK_CODE']) && $env['BANK_CODE'] !== '' ? $env['BANK_CODE'] : '0001';
    }
    $businessDate = bank_resolve_business_date($pdo);

    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    $txUuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);

    $sqlGroup = <<<SQL
INSERT INTO tx_groups (tx_uuid, idempotency_key, reversal_of_tx_group_id, business_date, tx_type, channel_code, memo, created_at)
VALUES (:uuid, :idem, NULL, :bdate, :tx_type, :channel, :memo, NOW(6))
SQL;
    $stmtGroup = $pdo->prepare($sqlGroup);
    $stmtGroup->execute([
        ':uuid' => $txUuid, ':idem' => $idempotencyKey, ':bdate' => $businessDate,
        ':tx_type' => 'TRANSFER', ':channel' => $channelCode, ':memo' => $memo,
    ]);
    $txGroupId = (int)$pdo->lastInsertId();

    $sqlEntry = <<<SQL
INSERT INTO ledger_entries (tx_group_id, subject_code, account_id, counterparty_id, counterparty_bank_code, currency_code, original_amount, exchange_rate, debit_amount, credit_amount, created_at)
VALUES (:gid, :sub, :acc, :cp, :bcode, :curr, :orig, :rate, :debit, :credit, NOW(6))
SQL;
    $stmtEntry = $pdo->prepare($sqlEntry);

    $totalOut = $amount + $fee;
    $stmtEntry->execute([
        ':gid' => $txGroupId, ':sub' => '2010', ':acc' => $fromId, ':cp' => $toId, ':bcode' => $bankCode,
        ':curr' => 'JPY', ':orig' => number_format($totalOut, 4, '.', ''), ':rate' => '1.000000', ':debit' => $totalOut, ':credit' => 0,
    ]);
    $stmtEntry->execute([
        ':gid' => $txGroupId, ':sub' => '2010', ':acc' => $toId, ':cp' => $fromId, ':bcode' => $bankCode,
        ':curr' => 'JPY', ':orig' => number_format($amount, 4, '.', ''), ':rate' => '1.000000', ':debit' => 0, ':credit' => $amount,
    ]);
    if ($fee > 0) {
        $stmtEntry->execute([
            ':gid' => $txGroupId, ':sub' => '4010', ':acc' => 0, ':cp' => $fromId, ':bcode' => $bankCode,
            ':curr' => 'JPY', ':orig' => number_format($fee, 4, '.', ''), ':rate' => '1.000000', ':debit' => 0, ':credit' => $fee,
        ]);
    }
}

