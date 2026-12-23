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
            subject_code CHAR(4) PRIMARY KEY COMMENT '勘定科目コード（例：2010=普通預金）',
            subject_name VARCHAR(64) NOT NULL COMMENT '勘定科目名',
            category ENUM('asset', 'liability', 'equity', 'revenue', 'expense') NOT NULL COMMENT '5区分（asset:資産, liability:負債, equity:純資産, revenue:収益, expense:費用）',
            normal_side ENUM('debit', 'credit') NOT NULL COMMENT '正常残高側（debit:借方, credit:貸方）',
            created_at DATETIME(6) NOT NULL COMMENT '作成日時'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='勘定科目マスタ（複式簿記の科目定義）'",
        "CREATE TABLE IF NOT EXISTS accounts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '口座番号（0:中央発券勘定, 1:中央発券金庫, 2以降:一般・店舗・スタッフ口座）',
            login_id VARCHAR(64) NOT NULL UNIQUE COMMENT 'ログインID',
            nickname VARCHAR(50) NOT NULL COMMENT '公開用ニックネーム・店舗名',
            role_rank INT NOT NULL DEFAULT 0 COMMENT '権限ランク（マイナス:制限, 0〜99:一般, 100〜199:インターン, 200〜299:行員, 300〜399:主任, 400〜999:役員, 1000以上:頭取）',
            auth_hash VARCHAR(255) NOT NULL COMMENT 'パスワードハッシュ',
            must_change_password TINYINT(1) NOT NULL DEFAULT 0 COMMENT '初回パスワード変更強制フラグ（1:要変更, 0:不要）',
            status ENUM('pending', 'active', 'frozen') NOT NULL DEFAULT 'active' COMMENT '口座状態（pending:承認待ち, active:有効, frozen:凍結中）',
            created_at DATETIME(6) NOT NULL COMMENT '口座作成日時',
            updated_at DATETIME(6) NOT NULL COMMENT '最終更新日時'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='口座マスタ（利用者・店舗・スタッフのアカウント情報）'",
        "CREATE TABLE IF NOT EXISTS system_ledger_limits (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '履歴ID',
            total_limit_yen BIGINT UNSIGNED NOT NULL COMMENT '承認済み通貨発行上限額（円）',
            approved_by_account_id BIGINT UNSIGNED NOT NULL COMMENT '承認した管理者の口座番号',
            prev_hash CHAR(64) NOT NULL COMMENT '直前レコードのSHA-256ハッシュ値（改ざん検知チェーン）',
            record_hash CHAR(64) NOT NULL UNIQUE COMMENT '本レコードのSHA-256ハッシュ値',
            created_at DATETIME(6) NOT NULL COMMENT '登録日時',
            CONSTRAINT fk_limits_account FOREIGN KEY (approved_by_account_id) REFERENCES accounts(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='通貨発行上限履歴（改ざん防止ハッシュチェーン付き）'",
        "CREATE TABLE IF NOT EXISTS audit_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '監査ログID',
            actor_account_id BIGINT UNSIGNED NULL COMMENT '操作実行者の口座番号（未ログイン時などはNULL）',
            action_type VARCHAR(64) NOT NULL COMMENT '操作種別（ログイン、口座承認、通貨発行など）',
            payload_json TEXT NOT NULL COMMENT '操作詳細データ（JSON形式）',
            prev_hash CHAR(64) NOT NULL COMMENT '直前ログのSHA-256ハッシュ値（改ざん検知チェーン）',
            record_hash CHAR(64) NOT NULL UNIQUE COMMENT '本ログのSHA-256ハッシュ値',
            created_at DATETIME(6) NOT NULL COMMENT '記録日時'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='システム監査ログ（改ざん防止ハッシュチェーン付き・更新削除禁止）'",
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
