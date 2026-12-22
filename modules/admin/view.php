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
    if ($scriptDir === '' || $scriptDir === '/') {
        return '';
    }
    return $scriptDir;
}

#[\NoDiscard]
function admin_load_tpl(string $relPath): string
{
    $fullPath = TEMPLATES_DIR . $relPath;
    if (!is_file($fullPath)) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    $content = file_get_contents($fullPath);
    if ($content === false) {
        throw new RuntimeException('Template read failed: ' . $relPath);
    }
    return $content;
}

#[\NoDiscard]
function admin_extract_block(string $template, string $blockName): string
{
    $startMarker = '<!-- ================= [BLOCK: ' . $blockName . '] ここからコピー ================= -->';
    $endMarker = '<!-- ================= [BLOCK: ' . $blockName . '] ここまでコピー ================= -->';
    $startPos = strpos($template, $startMarker);
    if ($startPos === false) {
        return '';
    }
    $contentStart = $startPos + strlen($startMarker);
    $endPos = strpos($template, $endMarker, $contentStart);
    if ($endPos === false) {
        return '';
    }
    return trim(substr($template, $contentStart, $endPos - $contentStart));
}

function admin_render_office(PDO $pdo, array $env, int $myRank, string $search, string $error, string $notice): void
{
    $basePath = admin_esc(admin_get_base_path());
    $csrf = admin_esc((string)($_SESSION['admin_csrf'] ?? ''));
    $unit = core_get_currency_unit($env);
    $unitEsc = admin_esc($unit);
    $isCentral = core_is_central_bank($env);

    $totStmt = $pdo->query("SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id > 0 AND subject_code = '2010'");
    $totalSupply = 0;
    if ($totStmt !== false) {
        $totalSupply = (int)$totStmt->fetchColumn();
    }

    $vaultStmt = $pdo->query("SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id = 1 AND subject_code = '2010'");
    $vaultSupply = 0;
    if ($vaultStmt !== false) {
        $vaultSupply = (int)$vaultStmt->fetchColumn();
    }

    $cntStmt = $pdo->query('SELECT COUNT(*) FROM accounts WHERE id > 1');
    $accountCount = 0;
    if ($cntStmt !== false) {
        $accountCount = (int)$cntStmt->fetchColumn();
    }

    $rawOfficeTpl = admin_load_tpl('/admin/office.html');

    $presidentBlock = '';
    if (core_is_president($myRank)) {
        $addOpt = '';
        $subChecked = 'checked';
        if ($isCentral) {
            $addOpt = '<label class="radio-inline"><input type="radio" name="mode" value="add" checked> 追加発行（＋増やす）</label>';
            $subChecked = '';
        }
        $presVars = [
            '{{BASE_PATH}}'       => $basePath,
            '{{CSRF_TOKEN}}'      => $csrf,
            '{{TOTAL_SUPPLY}}'    => number_format($totalSupply),
            '{{ACCOUNT_COUNT}}'   => number_format($accountCount),
            '{{PRES_SUPPLY}}'     => number_format($vaultSupply),
            '{{USER_SUPPLY}}'     => number_format($totalSupply - $vaultSupply),
            '{{CURRENCY_UNIT}}'   => $unitEsc,
            '{{ADD_MODE_OPTION}}' => $addOpt,
            '{{SUB_CHECKED}}'     => $subChecked,
        ];
        $presidentBlock = strtr(admin_extract_block($rawOfficeTpl, 'PRESIDENT_SUPPLY'), $presVars);
    }

    $disburseBlock = '';
    $extraJs = [];

    if ($myRank >= 300) {
        $disburseVars = [
            '{{BASE_PATH}}'     => $basePath,
            '{{CSRF_TOKEN}}'    => $csrf,
            '{{VAULT_BALANCE}}' => number_format($vaultSupply),
            '{{CURRENCY_UNIT}}' => $unitEsc,
        ];
        $disburseBlock = strtr(admin_extract_block($rawOfficeTpl, 'DISBURSE_CARD'), $disburseVars);
        $extraJs = [
            'assets/core/jsQR.js',
            'assets/admin/disburse_qr.js',
        ];
    }

    $errorBlock = '';
    if ($error !== '') {
        $errorBlock = '<div class="error">' . admin_esc($error) . '</div>';
    }

    $noticeBlock = '';
    if ($notice !== '') {
        $noticeBlock = '<div class="notice">' . admin_esc($notice) . '</div>';
    }

    $accounts = admin_fetch_accounts($pdo, $search);
    $officeVars = [
        '{{BASE_PATH}}'       => $basePath,
        '{{ERROR_BLOCK}}'     => $errorBlock,
        '{{NOTICE_BLOCK}}'    => $noticeBlock,
        '{{PRESIDENT_BLOCK}}' => $presidentBlock,
        '{{DISBURSE_BLOCK}}'  => $disburseBlock,
        '{{SEARCH}}'          => admin_esc($search),
        '{{ACCOUNT_ROWS}}'    => admin_build_rows_html($rawOfficeTpl, $accounts, $myRank, $csrf, $basePath, $unit),
    ];
    $body = strtr(admin_extract_block($rawOfficeTpl, 'OFFICE_MAIN'), $officeVars);

    core_render_layout($env, '銀行窓口（管理）', core_build_nav($myRank), $body, [], $extraJs);
}
