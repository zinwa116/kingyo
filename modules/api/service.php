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
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    service_name VARCHAR(64) NOT NULL,
    merchant_account_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
    key_prefix VARCHAR(24) NOT NULL,
    key_hash VARCHAR(255) NOT NULL,
    status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
    last_used_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;
    $sqlCodes = <<<SQL
CREATE TABLE IF NOT EXISTS oauth_auth_codes (
    code_hash CHAR(64) PRIMARY KEY,
    api_key_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    used_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;
    $pdo->exec($sqlKeys);
    $pdo->exec($sqlCodes);
    api_ensure_metrics_schema($pdo);
}

#[\NoDiscard]
function api_handle_post(PDO $pdo, array $post): array
{
    $action = (string)($post['action'] ?? '');
    $name = '';
    $rawMid = '';
    $merchantId = 1;
    $accStatus = false;
    $prefix = '';
    $fullKey = '';
    $keyId = 0;
    $testKey = '';
    $found = false;

    if ($action === 'emergency_stop') {
        api_set_emergency_stop($pdo, true);
        return ['issued_key' => '', 'error' => '', 'notice' => '緊急メンテナンスモードを有効化しました。一般利用および全APIを即時遮断しています。'];
    }
    if ($action === 'emergency_resume') {
        api_set_emergency_stop($pdo, false);
        return ['issued_key' => '', 'error' => '', 'notice' => '緊急メンテナンスモードを解除し、システム全体の稼働を再開しました。'];
    }
    if ($action === 'issue') {
        $name = trim((string)($post['service_name'] ?? ''));
        $rawMid = trim((string)($post['merchant_account_id'] ?? '1'));
        $merchantId = ($rawMid === '') ? 1 : (int)$rawMid;
        if ($name === '' || mb_strlen($name, 'UTF-8') > 64 || $merchantId <= 0) {
            return ['issued_key' => '', 'error' => '連携サービス名（1〜64文字）と有効な加盟店口座番号を入力してください。', 'notice' => ''];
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
        $pdo->prepare($sqlIns)->execute([':name' => $name, ':mid' => $merchantId, ':pref' => $prefix . '...', ':hash' => hash('sha256', $fullKey)]);
        return ['issued_key' => $fullKey, 'error' => '', 'notice' => '新しいAPIキーを発行しました。必ず今すぐ控えてください。'];
    }
    if ($action === 'revoke') {
        $keyId = (int)($post['key_id'] ?? 0);
        if ($keyId <= 0) { return ['issued_key' => '', 'error' => '対象キーが不正です。', 'notice' => '']; }
        $sqlRev = "UPDATE api_keys SET status = 'revoked' WHERE id = :id";
        $pdo->prepare($sqlRev)->execute([':id' => $keyId]);
        return ['issued_key' => '', 'error' => '', 'notice' => 'APIキーを即時停止しました。'];
    }
    if ($action === 'test') {
        $testKey = trim((string)($post['test_key'] ?? ''));
        $sqlChk = 'SELECT service_name, status FROM api_keys WHERE key_hash = :hash LIMIT 1';
        $chk = $pdo->prepare($sqlChk);
        $chk->execute([':hash' => hash('sha256', $testKey)]);
        $found = $chk->fetch(PDO::FETCH_ASSOC);
        if ($found === false) { return ['issued_key' => '', 'error' => '検証失敗：一致するAPIキーが見つかりません。', 'notice' => '']; }
        if ($found['status'] !== 'active') { return ['issued_key' => '', 'error' => '検証失敗：このAPIキーは停止済みです。', 'notice' => '']; }
        return ['issued_key' => '', 'error' => '', 'notice' => '検証成功：有効なキーです（連携先：' . (string)$found['service_name'] . '）'];
    }

    return ['issued_key' => '', 'error' => '不正な操作リクエストです。', 'notice' => ''];
}
