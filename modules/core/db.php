<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function core_connect_db(array $env): PDO
{
    static $cachedPdo = null;
    $requiredKeys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET'];
    $count = count($requiredKeys);
    $k = '';
    $dsn = '';
    $options = [];
    $tz = '+09:00';
    $sqlIso = 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ';
    $sqlTz = 'SET SESSION time_zone = :tz';
    $sqlMode = "SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION')";

    if ($cachedPdo instanceof PDO) {
        return $cachedPdo;
    }

    for ($i = 0; $i < $count; $i++) {
        $k = $requiredKeys[$i];
        if (!isset($env[$k]) || !is_string($env[$k]) || ($k !== 'DB_PASS' && $env[$k] === '')) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('Database configuration error.');
        }
    }

    $dsn = 'mysql:host=' . $env['DB_HOST'] . ';port=' . $env['DB_PORT'] . ';dbname=' . $env['DB_NAME'] . ';charset=' . $env['DB_CHARSET'];
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    if (isset($env['DB_TIMEZONE']) && is_string($env['DB_TIMEZONE']) && preg_match('/^[+-]\d{2}:\d{2}$/', $env['DB_TIMEZONE']) === 1) {
        $tz = $env['DB_TIMEZONE'];
    }

    try {
        $pdo = PDO::connect($dsn, $env['DB_USER'], $env['DB_PASS'], $options);
        $pdo->exec($sqlIso);
        $pdo->prepare($sqlTz)->execute([':tz' => $tz]);
        $pdo->exec($sqlMode);
        $cachedPdo = $pdo;
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Database connection or session initialization failed.');
    }

    return $cachedPdo;
}
