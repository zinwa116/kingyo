<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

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
    if ($apiKey === '' || $sig === '') {
        return null;
    }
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
