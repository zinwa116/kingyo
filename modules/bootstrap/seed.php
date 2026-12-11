<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function bootstrap_seed_master_and_system_accounts(PDO $pdo, string $now): void
{
    $subjects = [
        ['1010', '発券・日銀決済勘定', 'asset', 'debit'],
        ['2010', '普通預金', 'liability', 'credit'],
        ['4010', '受取手数料', 'revenue', 'credit'],
        ['4020', '為替差益', 'revenue', 'credit'],
        ['5010', '為替差損', 'expense', 'debit'],
    ];
    $sql = 'INSERT INTO account_subjects (subject_code, subject_name, category, normal_side, created_at) VALUES (:code, :name, :cat, :side, :created)';
    $stmtSub = $pdo->prepare($sql);
    $count = count($subjects);

    for ($i = 0; $i < $count; $i++) {
        $stmtSub->execute([
            ':code'    => $subjects[$i][0],
            ':name'    => $subjects[$i][1],
            ':cat'     => $subjects[$i][2],
            ':side'    => $subjects[$i][3],
            ':created' => $now,
        ]);
    }

    $origMode = '';
    $origModeStmt = $pdo->query('SELECT @@SESSION.sql_mode');
    if ($origModeStmt !== false) {
        $origMode = (string)$origModeStmt->fetchColumn();
    }

    $pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");
    try {
        $sqlAcc = 'INSERT INTO accounts (id, login_id, nickname, role_rank, auth_hash, must_change_password, status, created_at, updated_at) VALUES (:id, :login_id, :nickname, 0, :hash, 0, :status, :created, :updated)';
        $stmtAcc = $pdo->prepare($sqlAcc);
        $sysAccounts = [
            [0, 'system_central', '発券・決済勘定'],
            [1, 'system_vault', '中央発券金庫'],
        ];
        foreach ($sysAccounts as $acc) {
            $passHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
            $stmtAcc->execute([
                ':id'       => $acc[0],
                ':login_id' => $acc[1],
                ':nickname' => $acc[2],
                ':hash'     => $passHash,
                ':status'   => 'frozen',
                ':created'  => $now,
                ':updated'  => $now,
            ]);
        }
    } finally {
        $pdo->prepare('SET SESSION sql_mode = :mode')->execute([':mode' => $origMode]);
    }
}

function bootstrap_seed_initial_issuance(PDO $pdo, int $vaultId, string $bankCode, string $businessDate, string $now): void
{
    if ($vaultId !== 1) {
        throw new InvalidArgumentException('Vault account ID must be 1.');
    }

    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    $txUuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);

    $sqlGroup = 'INSERT INTO tx_groups (tx_uuid, idempotency_key, reversal_of_tx_group_id, business_date, tx_type, channel_code, memo, created_at) VALUES (:uuid, :idem, NULL, :bdate, :tx_type, :channel, :memo, :created)';
    $pdo->prepare($sqlGroup)->execute([
        ':uuid'    => $txUuid,
        ':idem'    => 'bootstrap_initial_issuance_0001',
        ':bdate'   => $businessDate,
        ':tx_type' => 'ISSUANCE',
        ':channel' => 'BOOTSTRAP',
        ':memo'    => '初期通貨発行',
        ':created' => $now,
    ]);
    $txGroupId = (int)$pdo->lastInsertId();

    $sqlEntry = 'INSERT INTO ledger_entries (tx_group_id, subject_code, account_id, counterparty_id, counterparty_bank_code, currency_code, original_amount, exchange_rate, debit_amount, credit_amount, created_at) VALUES (:gid, :sub, :acc, :cp, :bcode, :curr, :orig, :rate, :debit, :credit, :created)';
    $stmtEntry = $pdo->prepare($sqlEntry);
    $stmtEntry->execute([
        ':gid'     => $txGroupId,
        ':sub'     => '1010',
        ':acc'     => 0,
        ':cp'      => $vaultId,
        ':bcode'   => $bankCode,
        ':curr'    => 'JPY',
        ':orig'    => '1000000.0000',
        ':rate'    => '1.000000',
        ':debit'   => 1000000,
        ':credit'  => 0,
        ':created' => $now,
    ]);
    $stmtEntry->execute([
        ':gid'     => $txGroupId,
        ':sub'     => '2010',
        ':acc'     => $vaultId,
        ':cp'      => 0,
        ':bcode'   => $bankCode,
        ':curr'    => 'JPY',
        ':orig'    => '1000000.0000',
        ':rate'    => '1.000000',
        ':debit'   => 0,
        ':credit'  => 1000000,
        ':created' => $now,
    ]);
}
