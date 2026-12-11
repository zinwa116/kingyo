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
require_once MODULES_DIR . '/admin/service.php';
require_once MODULES_DIR . '/admin/view.php';

$env = core_load_env(ROOT_DIR . '/.env');
$pdo = core_connect_db($env);
bank_ensure_schema($pdo);

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;

$accountId = (int)($_SESSION['account_id'] ?? 0);
$sqlMe = 'SELECT id, role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1';
$meStmt = $pdo->prepare($sqlMe);
$meStmt->execute([':id' => $accountId]);
$me = $accountId > 0 ? $meStmt->fetch(PDO::FETCH_ASSOC) : false;

if ($me === false || ($me['status'] ?? '') !== 'active') {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . $basePath . '/login');
    exit;
}

$myRank = (int)$me['role_rank'];
$_SESSION['role_rank'] = $myRank;
$_SESSION['must_change_password'] = (int)$me['must_change_password'];

if ((int)$me['must_change_password'] === 1) {
    header('Location: ' . $basePath . '/password');
    exit;
}
if (!core_is_staff($myRank)) {
    header('Location: ' . $basePath . '/home');
    exit;
}

if (!isset($_SESSION['admin_csrf']) || !is_string($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$notice = '';
if (isset($_SESSION['admin_flash_notice']) && is_string($_SESSION['admin_flash_notice'])) {
    $notice = $_SESSION['admin_flash_notice'];
    unset($_SESSION['admin_flash_notice']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!hash_equals($_SESSION['admin_csrf'], $postedToken)) {
        http_response_code(403);
        $error = 'セキュリティトークンが無効です。ページを再読み込みしてください。';
    } elseif ($myRank === 100) {
        http_response_code(403);
        $error = 'インターン権限は閲覧専用のため、更新操作は実行できません。';
    } else {
        $result = admin_handle_post($pdo, $_POST, $myRank, $accountId);
        $error = $result['error'];
        if ($error === '') {
            $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['admin_flash_notice'] = $result['notice'];
            $targetPath = ($page === 'ledger') ? '/ledger' : '/office';
            header('Location: ' . $basePath . $targetPath);
            exit;
        }
    }
}

$searchQuery = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
if ($page === 'ledger' && core_can_view_ledger($myRank)) {
    admin_render_ledger($pdo, $env, $myRank, $error, $notice);
    exit;
}

admin_render_office($pdo, $env, $myRank, $searchQuery, $error, $notice);
