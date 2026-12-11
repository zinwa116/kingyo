<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/api/oauth_authorize.php';

function api_ensure_metrics_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS system_flags (
        flag_key VARCHAR(32) PRIMARY KEY COMMENT 'システム制御フラグ名（例：api_emergency_stop）',
        flag_value VARCHAR(64) NOT NULL COMMENT 'フラグ設定値（1:有効/停止中, 0:無効/通常稼働）',
        updated_at DATETIME(6) NOT NULL COMMENT '最終更新日時'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='システム運用状態フラグ管理テーブル'");

    $pdo->exec("CREATE TABLE IF NOT EXISTS api_perf_logs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'API計測ログID',
        endpoint VARCHAR(32) NOT NULL COMMENT '呼び出されたAPIエンドポイント名',
        status_code SMALLINT UNSIGNED NOT NULL COMMENT 'HTTPレスポンスステータスコード',
        duration_ms INT UNSIGNED NOT NULL COMMENT '処理所要時間（ミリ秒）',
        created_at DATETIME(6) NOT NULL COMMENT '計測記録日時'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API応答時間・パフォーマンス計測ログ'");

    $checked = true;
}

#[\NoDiscard]
function api_is_emergency_stopped(PDO $pdo): bool
{
    $stmt = $pdo->prepare("SELECT flag_value FROM system_flags WHERE flag_key = 'api_emergency_stop' LIMIT 1");
    $stmt->execute();
    return $stmt->fetchColumn() === '1';
}

function api_set_emergency_stop(PDO $pdo, bool $stop): void
{
    $val = '0';
    if ($stop) {
        $val = '1';
    }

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
    $stmt->execute([
        ':ep' => substr($endpoint, 0, 32),
        ':st' => max(0, min(999, $statusCode)),
        ':ms' => max(0, (int)round((hrtime(true) - $startNs) / 1_000_000)),
    ]);
}

#[\NoDiscard]
function api_fetch_perf_stats(PDO $pdo): array
{
    $stmt = $pdo->query('SELECT duration_ms FROM api_perf_logs ORDER BY id DESC LIMIT 100');
    $rows = [];
    if ($stmt !== false) {
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    $count = count($rows);
    if ($count === 0) {
        return ['count' => 0, 'avg_ms' => 0, 'max_ms' => 0];
    }

    $sum = 0;
    $max = 0;
    foreach ($rows as $row) {
        $val = (int)$row;
        $sum += $val;
        if ($val > $max) {
            $max = $val;
        }
    }
    return ['count' => $count, 'avg_ms' => (int)round($sum / $count), 'max_ms' => $max];
}
