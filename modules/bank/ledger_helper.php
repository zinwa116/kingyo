<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function bank_resolve_business_date(PDO $pdo): string
{
    $jstZone = timezone_open('Asia/Tokyo');
    $jstObj = false;
    if ($jstZone !== false) {
        $jstObj = date_create_immutable('now', $jstZone);
    }

    $todayStr = date('Y-m-d');
    if ($jstObj !== false) {
        $todayStr = $jstObj->format('Y-m-d');
    }

    $stmt = $pdo->query('SELECT MAX(business_date) FROM daily_closings');
    if ($stmt === false) {
        return $todayStr;
    }

    $lastClosedRaw = $stmt->fetchColumn();
    if (!is_string($lastClosedRaw) || $lastClosedRaw === '') {
        return $todayStr;
    }

    if ($lastClosedRaw < $todayStr) {
        return $todayStr;
    }

    if ($jstZone !== false) {
        $closedObj = date_create_immutable($lastClosedRaw, $jstZone);
        if ($closedObj !== false) {
            return $closedObj->modify('+1 day')->format('Y-m-d');
        }
    }

    $ts = strtotime($lastClosedRaw . ' +1 day');
    if ($ts !== false) {
        return date('Y-m-d', $ts);
    }

    return $todayStr;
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
    string $bankCode = '0000'
): void {
    $resolvedBankCode = '0000';
    if ($bankCode !== '') {
        $resolvedBankCode = $bankCode;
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
        ':uuid'    => $txUuid,
        ':idem'    => $idempotencyKey,
        ':bdate'   => $businessDate,
        ':tx_type' => 'TRANSFER',
        ':channel' => $channelCode,
        ':memo'    => $memo,
    ]);
    $txGroupId = (int)$pdo->lastInsertId();

    $sqlEntry = <<<SQL
INSERT INTO ledger_entries (tx_group_id, subject_code, account_id, counterparty_id, counterparty_bank_code, currency_code, original_amount, exchange_rate, debit_amount, credit_amount, created_at)
VALUES (:gid, :sub, :acc, :cp, :bcode, :curr, :orig, :rate, :debit, :credit, NOW(6))
SQL;
    $stmtEntry = $pdo->prepare($sqlEntry);

    $totalOut = $amount + $fee;
    $stmtEntry->execute([
        ':gid'    => $txGroupId,
        ':sub'    => '2010',
        ':acc'    => $fromId,
        ':cp'     => $toId,
        ':bcode'  => $resolvedBankCode,
        ':curr'   => 'JPY',
        ':orig'   => sprintf('%d.0000', $totalOut),
        ':rate'   => '1.000000',
        ':debit'  => $totalOut,
        ':credit' => 0,
    ]);
    $stmtEntry->execute([
        ':gid'    => $txGroupId,
        ':sub'    => '2010',
        ':acc'    => $toId,
        ':cp'     => $fromId,
        ':bcode'  => $resolvedBankCode,
        ':curr'   => 'JPY',
        ':orig'   => sprintf('%d.0000', $amount),
        ':rate'   => '1.000000',
        ':debit'  => 0,
        ':credit' => $amount,
    ]);
    if ($fee > 0) {
        $stmtEntry->execute([
            ':gid'    => $txGroupId,
            ':sub'    => '4010',
            ':acc'    => 0,
            ':cp'     => $fromId,
            ':bcode'  => $resolvedBankCode,
            ':curr'   => 'JPY',
            ':orig'   => sprintf('%d.0000', $fee),
            ':rate'   => '1.000000',
            ':debit'  => 0,
            ':credit' => $fee,
        ]);
    }
}
