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
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '取引グループID（伝票番号）',
            tx_uuid CHAR(36) NOT NULL UNIQUE COMMENT '取引一意識別UUID',
            idempotency_key VARCHAR(64) NOT NULL UNIQUE COMMENT '二重決済防止用べき等キー',
            reversal_of_tx_group_id BIGINT UNSIGNED NULL COMMENT '取消・反対仕訳の対象となる元取引グループID',
            business_date DATE NOT NULL COMMENT '営業日（日次締め基準日）',
            tx_type VARCHAR(32) NOT NULL COMMENT '取引種別（TRANSFER:送金, ISSUANCE:発行, RETIREMENT:回収, DISBURSE:窓口配布, REVERSAL:取消など）',
            channel_code VARCHAR(32) NOT NULL COMMENT '受付チャネル（WEB, API_PAY, API_GET, OFFICEなど）',
            memo VARCHAR(128) NOT NULL DEFAULT '' COMMENT '取引メモ・商品名・メッセージ',
            created_at DATETIME(6) NOT NULL COMMENT '取引発生日時',
            INDEX idx_tx_business_date (business_date),
            CONSTRAINT fk_tx_reversal FOREIGN KEY (reversal_of_tx_group_id) REFERENCES tx_groups(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='取引伝票ヘッダ（複式仕訳を束ねる親伝票・更新削除禁止）'",
        "CREATE TABLE IF NOT EXISTS ledger_entries (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '仕訳明細ID',
            tx_group_id BIGINT UNSIGNED NOT NULL COMMENT '親取引グループID',
            subject_code CHAR(4) NOT NULL COMMENT '勘定科目コード（例：2010=普通預金）',
            account_id BIGINT UNSIGNED NOT NULL COMMENT '対象口座番号',
            counterparty_id BIGINT UNSIGNED NOT NULL COMMENT '相手先口座番号（0:中央発券勘定）',
            counterparty_bank_code VARCHAR(16) NOT NULL DEFAULT '0000' COMMENT '相手先銀行コード（自銀行コードまたは他行コード）',
            currency_code CHAR(3) NOT NULL DEFAULT 'JPY' COMMENT '通貨コード（ISO 4217形式・標準JPY）',
            original_amount DECIMAL(20,4) NOT NULL COMMENT '元通貨建て取引金額',
            exchange_rate DECIMAL(18,6) NOT NULL DEFAULT 1.000000 COMMENT '適用為替レート（自通貨建ては1.000000）',
            debit_amount BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '借方金額（円・普通預金では出金額）',
            credit_amount BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '貸方金額（円・普通預金では入金額）',
            created_at DATETIME(6) NOT NULL COMMENT '仕訳記帳日時',
            INDEX idx_ledger_account (account_id, id),
            INDEX idx_ledger_subject (subject_code),
            CONSTRAINT fk_ledger_tx_group FOREIGN KEY (tx_group_id) REFERENCES tx_groups(id),
            CONSTRAINT fk_ledger_subject FOREIGN KEY (subject_code) REFERENCES account_subjects(subject_code),
            CONSTRAINT fk_ledger_account FOREIGN KEY (account_id) REFERENCES accounts(id),
            CONSTRAINT chk_debit_credit CHECK ((debit_amount > 0 AND credit_amount = 0) OR (debit_amount = 0 AND credit_amount > 0))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='総勘定元帳明細（借方・貸方の複式簿記仕訳・更新削除禁止）'",
        "CREATE TABLE IF NOT EXISTS daily_closings (
            business_date DATE PRIMARY KEY COMMENT '締め対象営業日',
            total_debit_yen BIGINT UNSIGNED NOT NULL COMMENT '当日借方合計金額（円）',
            total_credit_yen BIGINT UNSIGNED NOT NULL COMMENT '当日貸方合計金額（円）',
            total_deposit_yen BIGINT UNSIGNED NOT NULL COMMENT '締め時点の普通預金総残高（円）',
            total_issuance_yen BIGINT UNSIGNED NOT NULL COMMENT '締め時点の累計通貨発行額（円）',
            total_fee_revenue_yen BIGINT UNSIGNED NOT NULL COMMENT '締め時点の累計手数料収益（円）',
            closed_by_account_id BIGINT UNSIGNED NOT NULL COMMENT '日次締めを実行した管理者の口座番号',
            prev_hash CHAR(64) NOT NULL COMMENT '直前日次締めレコードのSHA-256ハッシュ値',
            closing_hash CHAR(64) NOT NULL UNIQUE COMMENT '本日次締めレコードのSHA-256ハッシュ値',
            closed_at DATETIME(6) NOT NULL COMMENT '日次締め確定日時',
            CONSTRAINT chk_closing_balance CHECK (total_debit_yen = total_credit_yen),
            CONSTRAINT fk_closing_account FOREIGN KEY (closed_by_account_id) REFERENCES accounts(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='日次締め確定台帳（貸借一致検証・ハッシュチェーン付き・更新削除禁止）'",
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
