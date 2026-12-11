<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/settings_store.php';

#[\NoDiscard]
function core_load_env(string $unusedPath = ''): array
{
    return core_load_settings(false);
}

#[\NoDiscard]
function core_get_currency_unit(array $env): string
{
    if (isset($env['CURRENCY_UNIT']) && is_string($env['CURRENCY_UNIT'])) {
        $unit = trim($env['CURRENCY_UNIT']);
        if ($unit !== '') {
            return $unit;
        }
    }
    return '円';
}

#[\NoDiscard]
function core_get_bank_code(array $env): string
{
    if (isset($env['BANK_CODE']) && is_string($env['BANK_CODE'])) {
        $code = trim($env['BANK_CODE']);
        if (preg_match('/^\d{4}$/', $code) === 1) {
            return $code;
        }
    }
    return '0000';
}

#[\NoDiscard]
function core_is_central_bank(array $env): bool
{
    return core_get_bank_code($env) === '0000';
}
