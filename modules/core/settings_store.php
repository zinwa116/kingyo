<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/rank_store.php';

#[\NoDiscard]
function core_settings_defaults(): array
{
    return [
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3306',
        'DB_NAME' => '',
        'DB_USER' => '',
        'DB_PASS' => '',
        'DB_CHARSET' => 'utf8mb4',
        'BANK_CODE' => '0000',
        'CENTRAL_BANK_URL' => '',
        'CENTRAL_BANK_API_KEY' => '',
        'BANK_NAME' => 'Kingyo',
        'BANK_SUBTITLE' => 'ミニネット銀行システム',
        'CURRENCY_UNIT' => '円',
        'ENABLE_TIP' => 'true',
        'MIN_LOGIN_ID_LEN' => '4',
        'MIN_PASSWORD_LEN' => '6',
    ];
}

#[\NoDiscard]
function core_settings_sqlite(): PDO
{
    $sqlite = core_rank_sqlite();
    $sqlite->exec('CREATE TABLE IF NOT EXISTS app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
    return $sqlite;
}

#[\NoDiscard]
function core_load_settings(bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }
    $settings = core_settings_defaults();
    $stmt = core_settings_sqlite()->query('SELECT setting_key, setting_value FROM app_settings');
    foreach ($stmt->fetchAll() as $row) {
        $k = (string)$row['setting_key'];
        if ($k !== '') {
            $settings[$k] = (string)$row['setting_value'];
        }
    }
    $cache = $settings;
    return $settings;
}

function core_save_settings(array $pairs): void
{
    $sqlite = core_settings_sqlite();
    $stmt = $sqlite->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value');
    foreach ($pairs as $k => $v) {
        $stmt->execute([':k' => (string)$k, ':v' => (string)$v]);
    }
    (void)core_load_settings(true);
}
