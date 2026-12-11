<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function core_open_mysql_pdo(array $cfg): PDO
{
    $requiredKeys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET'];
    foreach ($requiredKeys as $k) {
        if (!isset($cfg[$k]) || !is_string($cfg[$k]) || ($k !== 'DB_PASS' && $cfg[$k] === '')) {
            throw new RuntimeException('データベース設定が未完了です。');
        }
    }

    $dsn = 'mysql:host=' . $cfg['DB_HOST'] . ';port=' . $cfg['DB_PORT'] . ';dbname=' . $cfg['DB_NAME'] . ';charset=' . $cfg['DB_CHARSET'];
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $tz = '+09:00';
    if (isset($cfg['DB_TIMEZONE']) && is_string($cfg['DB_TIMEZONE']) && preg_match('/^[+-]\d{2}:\d{2}$/', $cfg['DB_TIMEZONE']) === 1) {
        $tz = $cfg['DB_TIMEZONE'];
    }

    $pdo = PDO::connect($dsn, $cfg['DB_USER'], $cfg['DB_PASS'], $options);
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->prepare('SET SESSION time_zone = :tz')->execute([':tz' => $tz]);
    $pdo->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION')");
    return $pdo;
}

#[\NoDiscard]
function core_connect_db(array $env): PDO
{
    static $cachedPdo = null;
    if ($cachedPdo instanceof PDO) {
        return $cachedPdo;
    }
    try {
        $cachedPdo = core_open_mysql_pdo($env);
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Database connection or session initialization failed.');
    }
    return $cachedPdo;
}
