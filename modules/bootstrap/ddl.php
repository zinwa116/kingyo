<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bootstrap/ddl_ledger.php';

#[\NoDiscard]
function bootstrap_create_tables(PDO $pdo): bool
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS account_subjects (
            subject_code CHAR(4) PRIMARY KEY,
            subject_name VARCHAR(64) NOT NULL,
            category ENUM('asset', 'liability', 'equity', 'revenue', 'expense') NOT NULL,
            normal_side ENUM('debit', 'credit') NOT NULL,
            created_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS accounts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            login_id VARCHAR(64) NOT NULL UNIQUE,
            nickname VARCHAR(50) NOT NULL,
            role_rank INT NOT NULL DEFAULT 0,
            auth_hash VARCHAR(255) NOT NULL,
            must_change_password TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('pending', 'active', 'frozen') NOT NULL DEFAULT 'active',
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS system_ledger_limits (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            total_limit_yen BIGINT UNSIGNED NOT NULL,
            approved_by_account_id BIGINT UNSIGNED NOT NULL,
            prev_hash CHAR(64) NOT NULL,
            record_hash CHAR(64) NOT NULL UNIQUE,
            created_at DATETIME(6) NOT NULL,
            CONSTRAINT fk_limits_account FOREIGN KEY (approved_by_account_id) REFERENCES accounts(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS audit_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            actor_account_id BIGINT UNSIGNED NULL,
            action_type VARCHAR(64) NOT NULL,
            payload_json TEXT NOT NULL,
            prev_hash CHAR(64) NOT NULL,
            record_hash CHAR(64) NOT NULL UNIQUE,
            created_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "DROP TRIGGER IF EXISTS trg_system_ledger_limits_no_update",
        "CREATE TRIGGER trg_system_ledger_limits_no_update BEFORE UPDATE ON system_ledger_limits FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UPDATE forbidden on system_ledger_limits'; END",
        "DROP TRIGGER IF EXISTS trg_system_ledger_limits_no_delete",
        "CREATE TRIGGER trg_system_ledger_limits_no_delete BEFORE DELETE ON system_ledger_limits FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DELETE forbidden on system_ledger_limits'; END",
        "DROP TRIGGER IF EXISTS trg_audit_logs_no_update",
        "CREATE TRIGGER trg_audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UPDATE forbidden on audit_logs'; END",
        "DROP TRIGGER IF EXISTS trg_audit_logs_no_delete",
        "CREATE TRIGGER trg_audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DELETE forbidden on audit_logs'; END"
    ];
    $count = count($statements);
    $i = 0;

    for ($i = 0; $i < $count; $i++) {
        $pdo->exec($statements[$i]);
    }

    return bootstrap_create_ledger_tables($pdo);
}
