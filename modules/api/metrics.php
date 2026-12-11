<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function api_ensure_metrics_schema(PDO $pdo): void
{
    static $checked = false;
    $sql = '';
    if ($checked) {
        return;
    }
    $sql = 'CREATE TABLE IF NOT EXISTS system_flags (flag_key VARCHAR(32) PRIMARY KEY, flag_value VARCHAR(64) NOT NULL, updated_at DATETIME(6) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec($sql);
    $sql = 'CREATE TABLE IF NOT EXISTS api_perf_logs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, endpoint VARCHAR(32) NOT NULL, status_code SMALLINT UNSIGNED NOT NULL, duration_ms INT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec($sql);
    $checked = true;
}

#[\NoDiscard]
function api_is_emergency_stopped(PDO $pdo): bool
{
    $sql = "SELECT flag_value FROM system_flags WHERE flag_key = 'api_emergency_stop' LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    return $stmt->fetchColumn() === '1';
}

function api_set_emergency_stop(PDO $pdo, bool $stop): void
{
    $val = $stop ? '1' : '0';
    $sql = "INSERT INTO system_flags (flag_key, flag_value, updated_at) VALUES ('api_emergency_stop', :v, NOW(6)) ON DUPLICATE KEY UPDATE flag_value = :v2, updated_at = NOW(6)";
    $lockFile = STORAGE_DIR . '/maintenance.lock';
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':v' => $val, ':v2' => $val]);
        if (($stop && file_put_contents($lockFile, '1', LOCK_EX) === false) || (!$stop && is_file($lockFile) && !unlink($lockFile))) {
            throw new RuntimeException('Failed to sync maintenance.lock');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function api_record_perf_log(PDO $pdo, string $endpoint, int $statusCode, float $startNs): void
{
    $sql = 'INSERT INTO api_perf_logs (endpoint, status_code, duration_ms, created_at) VALUES (:ep, :st, :ms, NOW(6))';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':ep' => substr($endpoint, 0, 32), ':st' => max(0, min(999, $statusCode)), ':ms' => max(0, (int)round((hrtime(true) - $startNs) / 1_000_000))]);
}

#[\NoDiscard]
function api_fetch_perf_stats(PDO $pdo): array
{
    $sql = 'SELECT duration_ms FROM api_perf_logs ORDER BY id DESC LIMIT 100';
    $stmt = $pdo->query($sql);
    $rows = ($stmt !== false) ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    $count = count($rows);
    $sum = 0;
    $max = 0;
    $i = 0;
    if ($count === 0) {
        return ['count' => 0, 'avg_ms' => 0, 'max_ms' => 0];
    }
    for ($i = 0; $i < $count; $i++) {
        $sum += (int)$rows[$i];
        $max = ((int)$rows[$i] > $max) ? (int)$rows[$i] : $max;
    }
    return ['count' => $count, 'avg_ms' => (int)round($sum / $count), 'max_ms' => $max];
}

function api_handle_oauth_authorize_code(PDO $pdo, float $startNs): void
{
    $accId = (int)($_SESSION['account_id'] ?? 0);
    $keyPrefix = is_string($_GET['client_prefix'] ?? null) ? trim($_GET['client_prefix']) : '';
    $sql = 'SELECT status, must_change_password FROM accounts WHERE id = :id LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $acc = false;
    $code = '';
    if (strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'cross-site' || $accId <= 0 || preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $keyPrefix) !== 1) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 400, ['ok' => false, 'error' => 'Invalid request or session.']);
        return;
    }
    $stmt->execute([':id' => $accId]);
    $acc = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($acc === false || $acc['status'] !== 'active' || (int)$acc['must_change_password'] !== 0) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 403, ['ok' => false, 'error' => 'Account is not eligible.']);
        return;
    }
    $sql = "SELECT id FROM api_keys WHERE key_prefix = :pref AND status = 'active' LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':pref' => $keyPrefix]);
    $keyId = (int)$stmt->fetchColumn();
    if ($keyId <= 0) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 404, ['ok' => false, 'error' => 'Client application not found.']);
        return;
    }
    $code = bin2hex(random_bytes(24));
    $sql = 'INSERT INTO oauth_auth_codes (code_hash, api_key_id, account_id, expires_at, created_at) VALUES (:ch, :kid, :aid, DATE_ADD(NOW(6), INTERVAL 5 MINUTE), NOW(6))';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':ch' => hash('sha256', $code), ':kid' => $keyId, ':aid' => $accId]);
    api_respond_logged($pdo, 'oauth_authorize', $startNs, 200, ['ok' => true, 'code' => $code, 'expires_in' => 300]);
}

