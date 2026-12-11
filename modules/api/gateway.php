<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bank/transfer.php';

function api_json_out(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function api_respond_logged(PDO $pdo, string $endpoint, float $startNs, int $status, array $payload): void
{
    api_record_perf_log($pdo, $endpoint, $status, $startNs);
    api_json_out($status, $payload);
}

#[\NoDiscard]
function api_verify_key_and_sig(PDO $pdo, string $rawBody): ?array
{
    $apiKey = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    $sig = trim((string)($_SERVER['HTTP_X_SIGNATURE'] ?? ''));
    if ($apiKey === '' || $sig === '') { return null; }
    $sqlKey = 'SELECT id, service_name, merchant_account_id, status FROM api_keys WHERE key_hash = :h LIMIT 1';
    $stmt = $pdo->prepare($sqlKey);
    $stmt->execute([':h' => hash('sha256', $apiKey)]);
    $keyRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($keyRow === false || $keyRow['status'] !== 'active' || !hash_equals(hash_hmac('sha256', $rawBody, $apiKey), $sig)) {
        return null;
    }
    $sqlUpd = 'UPDATE api_keys SET last_used_at = NOW(6) WHERE id = :id';
    $pdo->prepare($sqlUpd)->execute([':id' => (int)$keyRow['id']]);
    return $keyRow;
}

function api_handle_external_json(PDO $pdo): void
{
    $startNs = (float)hrtime(true);
    if (is_file(STORAGE_DIR . '/maintenance.lock') || api_is_emergency_stopped($pdo)) {
        api_respond_logged($pdo, 'api_v1', $startNs, 503, ['ok' => false, 'error' => 'Emergency circuit breaker is active.']);
        return;
    }
    $rawBody = (string)file_get_contents('php://input');
    $keyRow = api_verify_key_and_sig($pdo, $rawBody);
    if ($keyRow === null) { api_respond_logged($pdo, 'api_v1', $startNs, 401, ['ok' => false, 'error' => 'Invalid API key or signature.']); return; }
    $data = json_decode($rawBody, true);
    if (!is_array($data)) { api_respond_logged($pdo, 'api_v1', $startNs, 400, ['ok' => false, 'error' => 'Invalid JSON payload.']); return; }

    $action = strtoupper(trim((string)($data['action'] ?? '')));
    $userAccId = (int)($data['account_id'] ?? 0);
    $amount = (int)($data['amount'] ?? 0);
    $idemKey = trim((string)($data['idempotency_key'] ?? ''));
    $memo = trim((string)($data['memo'] ?? (string)$keyRow['service_name']));
    $merchantId = (int)$keyRow['merchant_account_id'];

    if (!in_array($action, ['PAY', 'GET'], true) || $userAccId <= 0 || $amount <= 0) {
        api_respond_logged($pdo, 'api_v1', $startNs, 400, ['ok' => false, 'error' => 'Invalid action, account_id, or amount.']);
        return;
    }
    if ($idemKey === '' || strlen($idemKey) > 128) {
        api_respond_logged($pdo, 'api_v1', $startNs, 400, ['ok' => false, 'error' => 'Valid idempotency_key (1-128 chars) is required.']);
        return;
    }

    $scopedIdem = 'api' . (int)$keyRow['id'] . '_' . hash('sha256', $idemKey);
    $err = bank_execute_transfer($pdo, ($action === 'PAY') ? $userAccId : $merchantId, ($action === 'PAY') ? $merchantId : $userAccId, $amount, $memo, ($action === 'PAY') ? 'API_PAY' : 'API_GET', $scopedIdem);
    if ($err !== '') { api_respond_logged($pdo, 'api_v1', $startNs, 422, ['ok' => false, 'error' => $err]); return; }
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
        $raw = (string)file_get_contents('php://input');
        $keyRow = api_verify_key_and_sig($pdo, $raw);
        $data = json_decode($raw, true);
        $code = is_array($data) ? trim((string)($data['code'] ?? '')) : '';
        if ($keyRow === null || $code === '') { api_respond_logged($pdo, 'oauth_token', $startNs, 401, ['ok' => false, 'error' => 'Unauthorized token request.']); return; }

        $pdo->beginTransaction();
        $codeHash = hash('sha256', $code);
        $sqlCode = "SELECT c.account_id, a.nickname FROM oauth_auth_codes c INNER JOIN accounts a ON c.account_id = a.id WHERE c.code_hash = :ch AND c.api_key_id = :kid AND c.used_at IS NULL AND c.expires_at > NOW(6) AND a.status = 'active' LIMIT 1 FOR UPDATE";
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
        api_respond_logged($pdo, 'oauth_token', $startNs, 200, ['ok' => true, 'account_id' => (int)$row['account_id'], 'nickname' => (string)$row['nickname']]);
        return;
    }
    api_handle_oauth_authorize_code($pdo, $startNs);
}
