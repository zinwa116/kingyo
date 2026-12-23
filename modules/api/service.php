<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/api/metrics.php';

function api_ensure_schema(PDO $pdo): void
{
    $sqlKeys = <<<SQL
CREATE TABLE IF NOT EXISTS api_keys (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'APIキーID',
    service_name VARCHAR(64) NOT NULL COMMENT '外部連携サービス・アプリ名',
    merchant_account_id BIGINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '決済代金を受け取る加盟店口座番号',
    key_prefix VARCHAR(24) NOT NULL COMMENT 'APIキー識別用プレフィックス（表示・検索用）',
    key_hash VARCHAR(255) NOT NULL COMMENT 'APIキー本体のSHA-256ハッシュ値',
    status ENUM('active', 'revoked') NOT NULL DEFAULT 'active' COMMENT 'キー状態（active:有効, revoked:失効・停止済み）',
    last_used_at DATETIME(6) NULL COMMENT '最終API利用日時',
    created_at DATETIME(6) NOT NULL COMMENT 'APIキー発行日時'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='外部API連携キー管理テーブル'
SQL;
    $sqlCodes = <<<SQL
CREATE TABLE IF NOT EXISTS oauth_auth_codes (
    code_hash CHAR(64) PRIMARY KEY COMMENT 'OAuth認可コードのSHA-256ハッシュ値',
    api_key_id BIGINT UNSIGNED NOT NULL COMMENT '認可を要求したAPIキーID',
    account_id BIGINT UNSIGNED NOT NULL COMMENT '認可を承認した利用者の口座番号',
    expires_at DATETIME(6) NOT NULL COMMENT '認可コード有効期限日時（発行から5分間）',
    used_at DATETIME(6) NULL COMMENT 'トークン交換に使用された日時（未使用はNULL）',
    created_at DATETIME(6) NOT NULL COMMENT '認可コード発行日時'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='OAuth認可コード一時管理テーブル（ワンタイム交換用）'
SQL;
    $pdo->exec($sqlKeys);
    $pdo->exec($sqlCodes);
    api_ensure_metrics_schema($pdo);
}

#[\NoDiscard]
function api_handle_post(PDO $pdo, array $post): array
{
    $action = (string)($post['action'] ?? '');
    $isStopped = is_file(STORAGE_DIR . '/maintenance.lock') || api_is_emergency_stopped($pdo);

    if ($action === 'emergency_stop') {
        api_set_emergency_stop($pdo, true);
        return ['issued_key' => '', 'error' => '', 'notice' => '緊急メンテナンスモードを有効化しました。一般利用および全APIを即時遮断しています。'];
    }
    if ($action === 'emergency_resume') {
        api_set_emergency_stop($pdo, false);
        return ['issued_key' => '', 'error' => '', 'notice' => '緊急メンテナンスモードを解除し、システム全体の稼働を再開しました。'];
    }
    if ($isStopped) {
        return ['issued_key' => '', 'error' => '現在緊急メンテナンス中のため、APIキーの発行・操作は停止しています。', 'notice' => ''];
    }

    if ($action === 'issue') {
        $name = trim((string)($post['service_name'] ?? ''));
        $rawMid = trim((string)($post['merchant_account_id'] ?? ''));
        $merchantId = 0;
        if ($rawMid !== '' && preg_match('/^[1-9][0-9]{0,17}$/', $rawMid) === 1) {
            $merchantId = (int)$rawMid;
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 64 || $merchantId <= 1) {
            return ['issued_key' => '', 'error' => '連携サービス名（1〜64文字）と有効な加盟店口座番号（2以上）を入力してください。', 'notice' => ''];
        }
        $sqlAcc = 'SELECT status FROM accounts WHERE id = :id LIMIT 1';
        $accStmt = $pdo->prepare($sqlAcc);
        $accStmt->execute([':id' => $merchantId]);
        $accStatus = $accStmt->fetchColumn();
        if ($accStatus !== 'active') {
            return ['issued_key' => '', 'error' => '指定された加盟店口座は存在しないか、有効ではありません。', 'notice' => ''];
        }
        $prefix = 'bk_live_' . bin2hex(random_bytes(4));
        $fullKey = $prefix . '_' . bin2hex(random_bytes(24));
        $sqlIns = "INSERT INTO api_keys (service_name, merchant_account_id, key_prefix, key_hash, status, created_at) VALUES (:name, :mid, :pref, :hash, 'active', NOW(6))";
        $pdo->prepare($sqlIns)->execute([
            ':name' => $name,
            ':mid'  => $merchantId,
            ':pref' => $prefix . '...',
            ':hash' => hash('sha256', $fullKey),
        ]);
        return ['issued_key' => $fullKey, 'error' => '', 'notice' => '新しいAPIキー（' . $name . '）を発行しました。必ず今すぐ控えてください。'];
    }

    if ($action === 'revoke') {
        $keyId = (int)($post['key_id'] ?? 0);
        if ($keyId <= 0) {
            return ['issued_key' => '', 'error' => '対象キーが不正です。', 'notice' => ''];
        }
        $stmtName = $pdo->prepare('SELECT service_name FROM api_keys WHERE id = :id LIMIT 1');
        $stmtName->execute([':id' => $keyId]);
        $serviceName = (string)$stmtName->fetchColumn();

        $sqlRev = "UPDATE api_keys SET status = 'revoked' WHERE id = :id";
        $pdo->prepare($sqlRev)->execute([':id' => $keyId]);

        $label = 'ID: ' . $keyId;
        if ($serviceName !== '') {
            $label = $serviceName . '（ID: ' . $keyId . '）';
        }
        return ['issued_key' => '', 'error' => '', 'notice' => 'APIキー「' . $label . '」を即時停止しました。'];
    }

    if ($action === 'test') {
        $testKey = trim((string)($post['test_key'] ?? ''));
        $sqlChk = 'SELECT service_name, status FROM api_keys WHERE key_hash = :hash LIMIT 1';
        $chk = $pdo->prepare($sqlChk);
        $chk->execute([':hash' => hash('sha256', $testKey)]);
        $found = $chk->fetch(PDO::FETCH_ASSOC);
        if ($found === false) {
            return ['issued_key' => '', 'error' => '検証失敗：一致するAPIキーが見つかりません。', 'notice' => ''];
        }
        if ($found['status'] !== 'active') {
            return ['issued_key' => '', 'error' => '検証失敗：このAPIキー（' . (string)$found['service_name'] . '）は停止済みです。', 'notice' => ''];
        }
        return ['issued_key' => '', 'error' => '', 'notice' => '検証成功：有効なキーです（連携先：' . (string)$found['service_name'] . '）'];
    }

    return ['issued_key' => '', 'error' => '不正な操作リクエストです。', 'notice' => ''];
}
