<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function bootstrap_create_ledger_tables(PDO $pdo): bool
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS tx_groups (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tx_uuid CHAR(36) NOT NULL UNIQUE,
            idempotency_key VARCHAR(64) NOT NULL UNIQUE,
            reversal_of_tx_group_id BIGINT UNSIGNED NULL,
            business_date DATE NOT NULL,
            tx_type VARCHAR(32) NOT NULL,
            channel_code VARCHAR(32) NOT NULL,
            memo VARCHAR(128) NOT NULL DEFAULT '',
            created_at DATETIME(6) NOT NULL,
            INDEX idx_tx_business_date (business_date),
            CONSTRAINT fk_tx_reversal FOREIGN KEY (reversal_of_tx_group_id) REFERENCES tx_groups(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS ledger_entries (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tx_group_id BIGINT UNSIGNED NOT NULL,
            subject_code CHAR(4) NOT NULL,
            account_id BIGINT UNSIGNED NOT NULL,
            counterparty_id BIGINT UNSIGNED NOT NULL,
            counterparty_bank_code VARCHAR(16) NOT NULL,
            currency_code CHAR(3) NOT NULL DEFAULT 'JPY',
            original_amount DECIMAL(20,4) NOT NULL,
            exchange_rate DECIMAL(18,6) NOT NULL DEFAULT 1.000000,
            debit_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
            credit_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME(6) NOT NULL,
            INDEX idx_ledger_account (account_id, id),
            INDEX idx_ledger_subject (subject_code),
            CONSTRAINT fk_ledger_tx_group FOREIGN KEY (tx_group_id) REFERENCES tx_groups(id),
            CONSTRAINT fk_ledger_subject FOREIGN KEY (subject_code) REFERENCES account_subjects(subject_code),
            CONSTRAINT fk_ledger_account FOREIGN KEY (account_id) REFERENCES accounts(id),
            CONSTRAINT chk_debit_credit CHECK ((debit_amount > 0 AND credit_amount = 0) OR (debit_amount = 0 AND credit_amount > 0))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS daily_closings (
            business_date DATE PRIMARY KEY,
            total_debit_yen BIGINT UNSIGNED NOT NULL,
            total_credit_yen BIGINT UNSIGNED NOT NULL,
            total_deposit_yen BIGINT UNSIGNED NOT NULL,
            total_issuance_yen BIGINT UNSIGNED NOT NULL,
            total_fee_revenue_yen BIGINT UNSIGNED NOT NULL,
            closed_by_account_id BIGINT UNSIGNED NOT NULL,
            prev_hash CHAR(64) NOT NULL,
            closing_hash CHAR(64) NOT NULL UNIQUE,
            closed_at DATETIME(6) NOT NULL,
            CONSTRAINT chk_closing_balance CHECK (total_debit_yen = total_credit_yen),
            CONSTRAINT fk_closing_account FOREIGN KEY (closed_by_account_id) REFERENCES accounts(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "DROP TRIGGER IF EXISTS trg_tx_groups_no_update",
        "CREATE TRIGGER trg_tx_groups_no_update BEFORE UPDATE ON tx_groups FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UPDATE forbidden on tx_groups'; END",
        "DROP TRIGGER IF EXISTS trg_tx_groups_no_delete",
        "CREATE TRIGGER trg_tx_groups_no_delete BEFORE DELETE ON tx_groups FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DELETE forbidden on tx_groups'; END",
        "DROP TRIGGER IF EXISTS trg_ledger_entries_no_update",
        "CREATE TRIGGER trg_ledger_entries_no_update BEFORE UPDATE ON ledger_entries FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UPDATE forbidden on ledger_entries'; END",
        "DROP TRIGGER IF EXISTS trg_ledger_entries_no_delete",
        "CREATE TRIGGER trg_ledger_entries_no_delete BEFORE DELETE ON ledger_entries FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DELETE forbidden on ledger_entries'; END",
        "DROP TRIGGER IF EXISTS trg_daily_closings_no_update",
        "CREATE TRIGGER trg_daily_closings_no_update BEFORE UPDATE ON daily_closings FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UPDATE forbidden on daily_closings'; END",
        "DROP TRIGGER IF EXISTS trg_daily_closings_no_delete",
        "CREATE TRIGGER trg_daily_closings_no_delete BEFORE DELETE ON daily_closings FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DELETE forbidden on daily_closings'; END"
    ];
    $count = count($statements);
    $i = 0;

    for ($i = 0; $i < $count; $i++) {
        $pdo->exec($statements[$i]);
    }

    return true;
}
