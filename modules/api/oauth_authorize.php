<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function api_handle_oauth_authorize_code(PDO $pdo, float $startNs): void
{
    $accId = (int)($_SESSION['account_id'] ?? 0);
    $keyPrefix = '';
    if (is_string($_GET['client_prefix'] ?? null)) {
        $keyPrefix = trim($_GET['client_prefix']);
    }

    if (strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'cross-site' || $accId <= 0 || preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $keyPrefix) !== 1) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 400, ['ok' => false, 'error' => 'Invalid request or session.']);
        return;
    }

    $stmt = $pdo->prepare('SELECT status, must_change_password FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accId]);
    $acc = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($acc === false || $acc['status'] !== 'active' || (int)$acc['must_change_password'] !== 0) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 403, ['ok' => false, 'error' => 'Account is not eligible.']);
        return;
    }

    $stmt = $pdo->prepare("SELECT id FROM api_keys WHERE key_prefix = :pref AND status = 'active' LIMIT 1");
    $stmt->execute([':pref' => $keyPrefix]);
    $keyId = (int)$stmt->fetchColumn();
    if ($keyId <= 0) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 404, ['ok' => false, 'error' => 'Client application not found.']);
        return;
    }

    $code = bin2hex(random_bytes(24));
    $stmt = $pdo->prepare('INSERT INTO oauth_auth_codes (code_hash, api_key_id, account_id, expires_at, created_at) VALUES (:ch, :kid, :aid, DATE_ADD(NOW(6), INTERVAL 5 MINUTE), NOW(6))');
    $stmt->execute([':ch' => hash('sha256', $code), ':kid' => $keyId, ':aid' => $accId]);
    api_respond_logged($pdo, 'oauth_authorize', $startNs, 200, ['ok' => true, 'code' => $code, 'expires_in' => 300]);
}
