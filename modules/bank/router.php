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
require_once MODULES_DIR . '/bank/transfer.php';
require_once MODULES_DIR . '/bank/account_update.php';
require_once MODULES_DIR . '/bank/lookup.php';
require_once MODULES_DIR . '/bank/view.php';

$env = core_load_env(ROOT_DIR . '/.env');
$pdo = core_connect_db($env);
bank_ensure_schema($pdo);

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;
$accountId = (int)($_SESSION['account_id'] ?? 0);

$sqlAcc = 'SELECT role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1';
$stmtAcc = $pdo->prepare($sqlAcc);
$stmtAcc->execute([':id' => $accountId]);
$accRow = $accountId > 0 ? $stmtAcc->fetch(PDO::FETCH_ASSOC) : false;

if ($accRow === false || ($accRow['status'] ?? '') !== 'active') {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . $basePath . '/login');
    exit;
}

$_SESSION['role_rank'] = (int)$accRow['role_rank'];
$_SESSION['must_change_password'] = (int)$accRow['must_change_password'];
$mustChangePw = ((int)$accRow['must_change_password'] === 1);

if ($mustChangePw && $page !== 'password') {
    if ($page === 'lookup_recipient') {
        http_response_code(403);
        exit;
    }
    header('Location: ' . $basePath . '/password');
    exit;
}

if ($page === 'lookup_recipient') {
    bank_handle_recipient_lookup($pdo, $env, $accountId);
    exit;
}

if (!isset($_SESSION['bank_csrf']) || !is_string($_SESSION['bank_csrf'])) {
    $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$notice = $mustChangePw ? '仮パスワードでログイン中です。新しいパスワードを設定してください。' : '';
if (isset($_SESSION['bank_flash_notice']) && is_string($_SESSION['bank_flash_notice'])) {
    $notice = $_SESSION['bank_flash_notice'];
    unset($_SESSION['bank_flash_notice']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!hash_equals($_SESSION['bank_csrf'], $postedToken)) {
        http_response_code(403);
        $error = 'セキュリティトークンが無効です。ページを再読み込みしてください。';
    } elseif ($page === 'home' && ($_POST['action'] ?? '') === 'transfer') {
        if (is_file(STORAGE_DIR . '/maintenance.lock')) {
            $error = '現在緊急メンテナンス中のため、送金処理は停止しています。';
        } else {
            $error = bank_execute_transfer($pdo, $accountId, (int)($_POST['to_account_id'] ?? 0), (int)($_POST['amount'] ?? 0), trim((string)($_POST['memo'] ?? '')));
            if ($error === '') {
                $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));
                $_SESSION['bank_flash_notice'] = '送金が完了しました。';
                header('Location: ' . $basePath . '/home');
                exit;
            }
        }
    } elseif ($page === 'nickname') {
        $error = bank_update_nickname($pdo, $accountId, (string)($_POST['nickname'] ?? ''));
        if ($error === '') {
            $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['bank_flash_notice'] = 'ニックネームを変更しました。';
            header('Location: ' . $basePath . '/nickname');
            exit;
        }
    } elseif ($page === 'password') {
        $next = (string)($_POST['new_password'] ?? '');
        $confirm = isset($_POST['new_password_confirm']) ? (string)$_POST['new_password_confirm'] : $next;
        $error = bank_update_password($pdo, $accountId, (string)($_POST['current_password'] ?? ''), $next, $confirm, (($env['APP_ENV'] ?? '') === 'local'));
        if ($error === '') {
            $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['must_change_password'] = 0;
            $_SESSION['bank_flash_notice'] = 'パスワードを変更しました。';
            header('Location: ' . $basePath . '/password');
            exit;
        }
    }
}

bank_render_page($pdo, $env, $accountId, $page, isset($_GET['pg']) ? max(1, (int)$_GET['pg']) : 1, $error, $notice);
