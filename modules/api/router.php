<?php

declare(strict_types=1);

if (!defined('MODULES_DIR') || !isset($page)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/env.php';
require_once MODULES_DIR . '/core/db.php';
require_once MODULES_DIR . '/core/ranks.php';
require_once MODULES_DIR . '/bank/schema.php';
require_once MODULES_DIR . '/api/metrics.php';
require_once MODULES_DIR . '/api/service.php';
require_once MODULES_DIR . '/api/gateway.php';
require_once MODULES_DIR . '/api/view.php';

$env = core_load_env(ROOT_DIR . '/.env');
$pdo = core_connect_db($env);
bank_ensure_schema($pdo);
api_ensure_schema($pdo);
api_ensure_metrics_schema($pdo);

$isStopped = is_file(STORAGE_DIR . '/maintenance.lock') || api_is_emergency_stopped($pdo);

if ($page === 'api_v1' || $page === 'oauth_token') {
    if ($isStopped) {
        http_response_code(503);
        header('Content-Type: application/json; charset=UTF-8');
        exit(json_encode(['error' => 'service_unavailable', 'message' => 'System is under maintenance.'], JSON_UNESCAPED_UNICODE));
    }
    if ($page === 'api_v1') {
        api_handle_external_json($pdo);
    } else {
        api_handle_oauth_flow($pdo, $env, $page);
    }
    exit;
}

if ($page === 'oauth_authorize' && $isStopped) {
    http_response_code(503);
    header('Content-Type: text/html; charset=UTF-8');
    readfile(TEMPLATES_DIR . '/maintenance.html');
    exit;
}

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = $scriptDir;
if ($scriptDir === '' || $scriptDir === '/') {
    $basePath = '';
}
$accountId = (int)($_SESSION['account_id'] ?? 0);
$sqlMe = 'SELECT role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1';
$meStmt = $pdo->prepare($sqlMe);
$meStmt->execute([':id' => $accountId]);
$me = false;
if ($accountId > 0) {
    $me = $meStmt->fetch(PDO::FETCH_ASSOC);
}

if ($me === false || ($me['status'] ?? '') !== 'active') {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . $basePath . '/login');
    exit;
}

$_SESSION['role_rank'] = (int)$me['role_rank'];
$_SESSION['must_change_password'] = (int)$me['must_change_password'];

if ((int)$me['must_change_password'] === 1) {
    header('Location: ' . $basePath . '/password');
    exit;
}
if ($page === 'oauth_authorize') {
    api_handle_oauth_flow($pdo, $env, $page);
    exit;
}
if ((int)$me['role_rank'] < 400) {
    header('Location: ' . $basePath . '/home');
    exit;
}

if (!isset($_SESSION['api_csrf']) || !is_string($_SESSION['api_csrf'])) {
    $_SESSION['api_csrf'] = bin2hex(random_bytes(32));
}

$issuedKey = '';
if (isset($_SESSION['api_flash_key']) && is_string($_SESSION['api_flash_key'])) {
    $issuedKey = $_SESSION['api_flash_key'];
}
$notice = '';
if (isset($_SESSION['api_flash_notice']) && is_string($_SESSION['api_flash_notice'])) {
    $notice = $_SESSION['api_flash_notice'];
}
$error = '';
unset($_SESSION['api_flash_key'], $_SESSION['api_flash_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $postedToken = $_POST['csrf_token'];
    }
    if (!hash_equals($_SESSION['api_csrf'], $postedToken)) {
        http_response_code(403);
        $error = 'セキュリティトークンが無効です。ページを再読み込みしてください。';
    } else {
        $result = api_handle_post($pdo, $_POST);
        $error = $result['error'];
        if ($error === '') {
            $_SESSION['api_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['api_flash_key'] = $result['issued_key'];
            $_SESSION['api_flash_notice'] = $result['notice'];
            header('Location: ' . $basePath . '/api_mgmt');
            exit;
        }
    }
}

api_render_mgmt($pdo, $env, $issuedKey, $error, $notice);
