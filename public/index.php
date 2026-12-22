<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80500) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('PHP 8.5 or higher is required.');
}

if (is_file(__DIR__ . '/index.html')) {
    http_response_code(503);
    header('Content-Type: text/html; charset=UTF-8');
    readfile(__DIR__ . '/index.html');
    exit;
}

require_once dirname(__DIR__) . '/config.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure'   => $isHttps,
    ]);
}

if (!is_file(STORAGE_DIR . '/bootstrap.lock') || isset($_SESSION['bootstrap_done'])) {
    require_once MODULES_DIR . '/bootstrap/router.php';
    exit;
}

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = $scriptDir;
if ($scriptDir === '' || $scriptDir === '/') {
    $basePath = '';
}
$loginUrl = $basePath . '/login';

$page = '';
if (isset($_GET['p']) && is_string($_GET['p']) && $_GET['p'] !== '') {
    $page = $_GET['p'];
} else {
    $reqPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($basePath !== '' && str_starts_with($reqPath, $basePath)) {
        $reqPath = substr($reqPath, strlen($basePath));
    }
    $cleanPath = trim($reqPath, '/');
    if ($cleanPath === '' || $cleanPath === 'index.php') {
        $page = 'home';
    } else {
        $slashMap = [
            'api/v1'           => 'api_v1',
            'api/mgmt'         => 'api_mgmt',
            'oauth/authorize'  => 'oauth_authorize',
            'oauth/token'      => 'oauth_token',
            'lookup-recipient' => 'lookup_recipient',
            'qr-sign'          => 'qr_sign',
        ];
        $page = $slashMap[$cleanPath] ?? $cleanPath;
    }
}

$routes = [
    'home'             => 'bank',
    'receive'          => 'bank',
    'passbook'         => 'bank',
    'login'            => 'auth',
    'register'         => 'auth',
    'logout'           => 'auth',
    'nickname'         => 'bank',
    'password'         => 'bank',
    'lookup_recipient' => 'bank',
    'qr_sign'          => 'bank',
    'office'           => 'admin',
    'ledger'           => 'admin',
    'api_mgmt'         => 'api',
    'api_v1'           => 'api',
    'oauth_authorize'  => 'api',
    'oauth_token'      => 'api',
    'system'           => 'system',
];

if (!array_key_exists($page, $routes)) {
    header('Location: ' . $loginUrl);
    exit;
}

if (is_file(STORAGE_DIR . '/maintenance.lock')) {
    if (in_array($page, ['api_v1', 'oauth_token'], true)) {
        http_response_code(503);
        header('Content-Type: application/json; charset=UTF-8');
        exit(json_encode(['error' => 'service_unavailable', 'message' => 'System is under maintenance.'], JSON_UNESCAPED_UNICODE));
    }
    $sessRank = (int)($_SESSION['role_rank'] ?? 0);
    $isMaintAllowed = ($sessRank >= 1000) || in_array($page, ['login', 'logout'], true)
        || ($sessRank >= 400 && in_array($page, ['api_mgmt', 'office', 'ledger'], true));

    if (!$isMaintAllowed) {
        if (empty($_SESSION['account_id'])) {
            header('Location: ' . $loginUrl);
            exit;
        }
        http_response_code(503);
        header('Content-Type: text/html; charset=UTF-8');
        readfile(TEMPLATES_DIR . '/maintenance.html');
        exit;
    }
}

if (!in_array($page, ['login', 'register', 'api_v1', 'oauth_token'], true) && empty($_SESSION['account_id'])) {
    header('Location: ' . $loginUrl);
    exit;
}

$modulePath = MODULES_DIR . '/' . $routes[$page] . '/router.php';
if (!is_file($modulePath)) {
    header('Location: ' . $loginUrl);
    exit;
}

require_once $modulePath;
