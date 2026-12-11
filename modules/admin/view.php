<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/nav.php';
require_once MODULES_DIR . '/core/view.php';
require_once MODULES_DIR . '/admin/view_ledger.php';
require_once MODULES_DIR . '/admin/view_office_helper.php';

#[\NoDiscard]
function admin_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

#[\NoDiscard]
function admin_get_base_path(): string
{
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    return ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;
}

#[\NoDiscard]
function admin_load_tpl(string $relPath): string
{
    $fullPath = TEMPLATES_DIR . $relPath;
    $content = is_file($fullPath) ? file_get_contents($fullPath) : false;
    if ($content === false) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    return $content;
}

function admin_render_office(PDO $pdo, array $env, int $myRank, string $search, string $error, string $notice): void
{
    $basePath = admin_esc(admin_get_base_path());
    $csrf = admin_esc((string)($_SESSION['admin_csrf'] ?? ''));
    $unit = core_get_currency_unit($env);
    $unitEsc = admin_esc($unit);
    $isCentral = core_is_central_bank($env);

    $totStmt = $pdo->query("SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id > 0 AND subject_code = '2010'");
    $totalSupply = ($totStmt !== false) ? (int)$totStmt->fetchColumn() : 0;

    $vaultStmt = $pdo->query("SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id = 1 AND subject_code = '2010'");
    $vaultSupply = ($vaultStmt !== false) ? (int)$vaultStmt->fetchColumn() : 0;

    $cntStmt = $pdo->query('SELECT COUNT(*) FROM accounts WHERE id > 1');
    $accountCount = ($cntStmt !== false) ? (int)$cntStmt->fetchColumn() : 0;

    $presidentBlock = '';
    if (core_is_president($myRank)) {
        $addOpt = $isCentral ? '<label><input type="radio" name="mode" value="add" checked> 追加発行（＋増やす）</label>' : '';
        $presVars = [
            '{{BASE_PATH}}'       => $basePath,
            '{{CSRF_TOKEN}}'      => $csrf,
            '{{TOTAL_SUPPLY}}'    => number_format($totalSupply),
            '{{ACCOUNT_COUNT}}'   => number_format($accountCount),
            '{{PRES_SUPPLY}}'     => number_format($vaultSupply),
            '{{USER_SUPPLY}}'     => number_format($totalSupply - $vaultSupply),
            '{{CURRENCY_UNIT}}'   => $unitEsc,
            '{{ADD_MODE_OPTION}}' => $addOpt,
            '{{SUB_CHECKED}}'     => $isCentral ? '' : 'checked',
        ];
        $presidentBlock = strtr(admin_load_tpl('/admin/president_supply.html'), $presVars);
    }

    $disburseBlock = '';
    $extraCss = [
        'assets/admin/admin.css?v=1',
        'assets/admin/tables.css?v=1',
    ];
    $extraJs = [];

    if ($myRank >= 300) {
        $disburseVars = [
            '{{BASE_PATH}}'     => $basePath,
            '{{CSRF_TOKEN}}'    => $csrf,
            '{{VAULT_BALANCE}}' => number_format($vaultSupply),
            '{{CURRENCY_UNIT}}' => $unitEsc,
        ];
        $disburseBlock = strtr(admin_load_tpl('/admin/disburse_card.html'), $disburseVars);
        $extraCss[] = 'assets/admin/disburse_qr.css?v=1';
        $extraJs = [
            'assets/core/jsQR.js',
            'assets/admin/disburse_qr.js?v=1',
        ];
    }

    $accounts = admin_fetch_accounts($pdo, $search);
    $officeVars = [
        '{{BASE_PATH}}'       => $basePath,
        '{{ERROR_BLOCK}}'     => ($error !== '') ? '<div class="error">' . admin_esc($error) . '</div>' : '',
        '{{NOTICE_BLOCK}}'    => ($notice !== '') ? '<div class="notice">' . admin_esc($notice) . '</div>' : '',
        '{{PRESIDENT_BLOCK}}' => $presidentBlock,
        '{{DISBURSE_BLOCK}}'  => $disburseBlock,
        '{{SEARCH}}'          => admin_esc($search),
        '{{ACCOUNT_ROWS}}'    => admin_build_rows_html($accounts, $myRank, $csrf, $basePath, $unit),
    ];
    $body = strtr(admin_load_tpl('/admin/office.html'), $officeVars);

    core_render_layout($env, '銀行窓口（管理）', core_build_nav($myRank), $body, $extraCss, $extraJs);
}
