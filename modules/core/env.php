<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function core_load_env(string $filePath): array
{
    static $cache = [];
    $rawLines = false;
    $lines = [];
    $count = 0;
    $env = [];
    $line = '';
    $eqPos = false;
    $key = '';
    $val = '';
    $len = 0;
    $first = '';
    $last = '';

    if (isset($cache[$filePath])) {
        return $cache[$filePath];
    }
    if (!is_file($filePath) || !is_readable($filePath)) {
        throw new RuntimeException('Environment configuration file not found or unreadable.');
    }

    $rawLines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($rawLines === false) {
        throw new RuntimeException('Failed to read environment configuration file.');
    }

    $lines = array_values($rawLines);
    $count = count($lines);

    for ($i = 0; $i < $count; $i++) {
        $line = trim($lines[$i]);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $eqPos));
        $val = trim(substr($line, $eqPos + 1));
        if ($key === '') {
            continue;
        }

        $len = strlen($val);
        $first = ($len >= 2) ? $val[0] : '';
        $last = ($len >= 2) ? $val[$len - 1] : '';
        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            $val = substr($val, 1, $len - 2);
        } else {
            $val = trim((string)preg_replace('/\s+#.*$/', '', $val));
        }
        $env[$key] = $val;
    }

    $cache[$filePath] = $env;
    return $env;
}
