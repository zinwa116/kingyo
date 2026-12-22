<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/ranks.php';

#[\NoDiscard]
function core_build_nav(int $roleRank): string
{
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    $basePath = $scriptDir;
    if ($scriptDir === '' || $scriptDir === '/') {
        $basePath = '';
    }
    $rawPath = '';
    $cleanPath = '';
    $current = '';
    $items = [];
    $nav = '';
    $href = '';
    $slashMap = [
        'api/v1'           => 'api_v1',
        'api/mgmt'         => 'api_mgmt',
        'oauth/authorize'  => 'oauth_authorize',
        'oauth/token'      => 'oauth_token',
        'lookup-recipient' => 'lookup_recipient',
    ];

    if (isset($_GET['p']) && is_string($_GET['p']) && $_GET['p'] !== '') {
        $cleanPath = trim($_GET['p'], '/');
    } else {
        $rawPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($rawPath, $basePath)) {
            $rawPath = substr($rawPath, strlen($basePath));
        }
        $cleanPath = trim($rawPath, '/');
    }

    if ($cleanPath === '' || $cleanPath === 'index.php') {
        $current = 'home';
    } elseif (isset($slashMap[$cleanPath])) {
        $current = $slashMap[$cleanPath];
    } else {
        $current = $cleanPath;
    }

    $items['home'] = 'マイページ';
    if (core_can_access_office($roleRank)) {
        $items['office'] = '銀行窓口（管理）';
    }
    if (core_can_view_ledger($roleRank)) {
        $items['ledger'] = '決算書・総勘定元帳';
    }
    if ($roleRank >= 400) {
        $items['api_mgmt'] = '外部連携・API管理';
    }
    if (core_is_president($roleRank)) {
        $items['system'] = 'システム制御';
    }
    $items['nickname'] = 'ニックネーム変更';
    $items['password'] = 'パスワード変更';
    $items['logout'] = 'ログアウト';

    foreach ($items as $key => $label) {
        if ($key !== $current) {
            $href = $basePath . '/' . $key;
            $nav .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
        }
    }
    return $nav;
}
