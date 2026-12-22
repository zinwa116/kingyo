<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bank/transfer.php';
require_once MODULES_DIR . '/api/gateway_helper.php';

#[\NoDiscard]
function api_has_user_oauth_consent(PDO $pdo, int $apiKeyId, int $accountId): bool
{
    $sql = <<<SQL
SELECT 1
FROM oauth_auth_codes
WHERE api_key_id = :kid
  AND account_id = :aid
  AND used_at IS NOT NULL
LIMIT 1
SQL;
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':kid' => $apiKeyId,
        ':aid' => $accountId,
    ]);
    return $stmt->fetchColumn() !== false;
}

function api_handle_external_json(PDO $pdo): void
{
    $startNs = (float)hrtime(true);
    if (is_file(STORAGE_DIR . '/maintenance.lock') || api_is_emergency_stopped($pdo)) {
        api_respond_logged($pdo, 'api_v1', $startNs, 503, ['ok' => false, 'error' => 'Emergency circuit breaker is active.']);
        return;
    }

    $method = '';
    if (is_string($_SERVER['REQUEST_METHOD'] ?? null)) {
        $method = $_SERVER['REQUEST_METHOD'];
    }
    if ($method !== 'POST') {
        api_respond_logged($pdo, 'api_v1', $startNs, 405, ['ok' => false, 'error' => 'Method Not Allowed.']);
        return;
    }

    $rawBody = (string)file_get_contents('php://input');
    $keyRow = api_verify_key_and_sig($pdo, $rawBody);
    if ($keyRow === null) {
        api_respond_logged($pdo, 'api_v1', $startNs, 401, ['ok' => false, 'error' => 'Invalid API key or signature.']);
        return;
    }

    $data = json_decode($rawBody, true);
    if (!is_array($data)) {
        api_respond_logged($pdo, 'api_v1', $startNs, 400, ['ok' => false, 'error' => 'Invalid JSON payload.']);
        return;
    }

    $action = strtoupper(trim((string)($data['action'] ?? '')));
    $userAccId = (int)($data['account_id'] ?? 0);
    $amount = (int)($data['amount'] ?? 0);
    $idemKey = trim((string)($data['idempotency_key'] ?? ''));
    $memo = trim((string)($data['memo'] ?? (string)$keyRow['service_name']));
    $apiKeyId = (int)$keyRow['id'];
    $merchantId = (int)$keyRow['merchant_account_id'];

    if (!in_array($action, ['PAY', 'GET'], true) || $userAccId <= 1 || $amount <= 0) {
        api_respond_logged($pdo, 'api_v1', $startNs, 400, ['ok' => false, 'error' => 'Invalid action, account_id, or amount.']);
        return;
    }
    if ($idemKey === '' || strlen($idemKey) > 128) {
        api_respond_logged($pdo, 'api_v1', $startNs, 400, ['ok' => false, 'error' => 'Valid idempotency_key (1-128 chars) is required.']);
        return;
    }

    if ($action === 'PAY') {
        if (!api_has_user_oauth_consent($pdo, $apiKeyId, $userAccId)) {
            api_respond_logged($pdo, 'api_v1', $startNs, 403, ['ok' => false, 'error' => 'User OAuth authorization is required before charging this account.']);
            return;
        }
        $fromId = $userAccId;
        $toId = $merchantId;
        $channelCode = 'API_PAY';
    } else {
        $fromId = $merchantId;
        $toId = $userAccId;
        $channelCode = 'API_GET';
    }

    $currencyUnit = core_get_currency_unit(core_load_settings(false));
    $scopedIdem = 'api' . $apiKeyId . '_' . hash('sha256', $idemKey);
    $err = bank_execute_transfer($pdo, $fromId, $toId, $amount, $memo, $channelCode, $scopedIdem, $currencyUnit);
    if ($err !== '') {
        api_respond_logged($pdo, 'api_v1', $startNs, 422, ['ok' => false, 'error' => $err]);
        return;
    }

    api_respond_logged($pdo, 'api_v1', $startNs, 200, ['ok' => true, 'action' => $action, 'amount' => $amount]);
}

function api_handle_oauth_flow(PDO $pdo, array $env, string $page): void
{
    $startNs = (float)hrtime(true);
    if (is_file(STORAGE_DIR . '/maintenance.lock') || api_is_emergency_stopped($pdo)) {
        api_respond_logged($pdo, $page, $startNs, 503, ['ok' => false, 'error' => 'Emergency circuit breaker is active.']);
        return;
    }

    if ($page === 'oauth_token') {
        $method = '';
        if (is_string($_SERVER['REQUEST_METHOD'] ?? null)) {
            $method = $_SERVER['REQUEST_METHOD'];
        }
        if ($method !== 'POST') {
            api_respond_logged($pdo, 'oauth_token', $startNs, 405, ['ok' => false, 'error' => 'Method Not Allowed.']);
            return;
        }

        $raw = (string)file_get_contents('php://input');
        $keyRow = api_verify_key_and_sig($pdo, $raw);
        $data = json_decode($raw, true);

        $code = '';
        if (is_array($data)) {
            $code = trim((string)($data['code'] ?? ''));
        }
        if ($keyRow === null || $code === '') {
            api_respond_logged($pdo, 'oauth_token', $startNs, 401, ['ok' => false, 'error' => 'Unauthorized token request.']);
            return;
        }

        try {
            $pdo->beginTransaction();
            $codeHash = hash('sha256', $code);
            $sqlCode = <<<SQL
SELECT c.account_id, a.nickname
FROM oauth_auth_codes c
INNER JOIN accounts a ON c.account_id = a.id
WHERE c.code_hash = :ch
  AND c.api_key_id = :kid
  AND c.used_at IS NULL
  AND c.expires_at > NOW(6)
  AND a.status = 'active'
LIMIT 1 FOR UPDATE
SQL;
            $stmt = $pdo->prepare($sqlCode);
            $stmt->execute([':ch' => $codeHash, ':kid' => (int)$keyRow['id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $sqlUse = 'UPDATE oauth_auth_codes SET used_at = NOW(6) WHERE code_hash = :ch AND used_at IS NULL';
            $upd = $pdo->prepare($sqlUse);
            if ($row === false || !$upd->execute([':ch' => $codeHash]) || $upd->rowCount() !== 1) {
                $pdo->rollBack();
                api_respond_logged($pdo, 'oauth_token', $startNs, 400, ['ok' => false, 'error' => 'Invalid or expired authorization code.']);
                return;
            }

            $pdo->commit();
            api_respond_logged($pdo, 'oauth_token', $startNs, 200, [
                'ok'         => true,
                'account_id' => (int)$row['account_id'],
                'nickname'   => (string)$row['nickname'],
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            api_respond_logged($pdo, 'oauth_token', $startNs, 500, ['ok' => false, 'error' => 'Internal server error during token exchange.']);
        }
        return;
    }

    api_handle_oauth_authorize_code($pdo, $env, $startNs);
}
