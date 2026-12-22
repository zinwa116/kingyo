<?php

declare(strict_types=1);

if (!defined('MODULES_DIR') || !isset($page)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/env.php';
require_once MODULES_DIR . '/core/db.php';
require_once MODULES_DIR . '/core/ranks.php';
require_once MODULES_DIR . '/core/view.php';
require_once MODULES_DIR . '/auth/security.php';

$env = core_load_env(ROOT_DIR . '/.env');
$minLoginIdLen = max(1, min(32, (int)($env['MIN_LOGIN_ID_LEN'] ?? 4)));
$minPasswordLen = max(1, min(72, (int)($env['MIN_PASSWORD_LEN'] ?? 6)));
$isEventOpen = is_file(STORAGE_DIR . '/event_open.lock');
$isMaint = is_file(STORAGE_DIR . '/maintenance.lock');
$pdo = core_connect_db($env);
auth_ensure_rate_limit_table($pdo);

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = $scriptDir;
if ($scriptDir === '' || $scriptDir === '/') {
    $basePath = '';
}

if ($page === 'logout') {
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        http_response_code(403);
        exit('Cross-site logout forbidden.');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: ' . $basePath . '/login');
    exit;
}

if ($isMaint && $page === 'register') {
    header('Location: ' . $basePath . '/login');
    exit;
}

if (!isset($_SESSION['auth_csrf']) || !is_string($_SESSION['auth_csrf'])) {
    $_SESSION['auth_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
if ($isMaint) {
    $error = '【緊急メンテナンス中】現在、一般のお客様のログインおよび新規登録は停止しております。行員のみログイン可能です。';
}

$notice = '';
if (isset($_SESSION['auth_flash_error']) && is_string($_SESSION['auth_flash_error'])) {
    $error = $_SESSION['auth_flash_error'];
    unset($_SESSION['auth_flash_error']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $postedToken = $_POST['csrf_token'];
    }
    if (!hash_equals($_SESSION['auth_csrf'], $postedToken)) {
        $_SESSION['auth_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['auth_flash_error'] = '操作の有効期限が切れました。もう一度入力して送信してください。';
        header('Location: ' . $basePath . '/' . $page);
        exit;
    } elseif ($page === 'register') {
        $loginId = trim((string)($_POST['login_id'] ?? ''));
        $nickname = trim((string)($_POST['nickname'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $passwordConfirm = $password;
        if (isset($_POST['password_confirm']) && is_string($_POST['password_confirm'])) {
            $passwordConfirm = $_POST['password_confirm'];
        }
        $ipHash = auth_get_client_ip_hash($env);
        $regIpHash = hash('sha256', 'reg|' . $ipHash);
        $error = auth_process_register($pdo, $loginId, $nickname, $password, $passwordConfirm, $minLoginIdLen, $minPasswordLen, $regIpHash, $isEventOpen);
        if ($error === '') {
            $_SESSION['auth_csrf'] = bin2hex(random_bytes(32));
            $notice = '口座開設を申請しました。行員の承認をお待ちください。';
        }
    } elseif ($page === 'login') {
        $ipHash = auth_get_client_ip_hash($env);
        if (!$isEventOpen && auth_is_ip_locked($pdo, $ipHash)) {
            http_response_code(429);
            $error = 'ログイン試行回数の上限に達しました。15分後に再度お試しください。';
        } else {
            $loginResult = auth_attempt_login($pdo, $ipHash, trim((string)($_POST['login_id'] ?? '')), (string)($_POST['password'] ?? ''), $isEventOpen);
            if ($loginResult['ok'] === true) {
                $rank = (int)$loginResult['role_rank'];
                if ($isMaint && $rank < 400) {
                    $error = '現在システムメンテナンス中のため、一般のお客様はログインできません。';
                } else {
                    session_regenerate_id(true);
                    unset($_SESSION['auth_csrf'], $_SESSION['auth_flash_error']);
                    $_SESSION['account_id'] = (int)$loginResult['account_id'];
                    $_SESSION['nickname'] = (string)$loginResult['nickname'];
                    $_SESSION['role_rank'] = $rank;
                    $_SESSION['must_change_password'] = (int)$loginResult['must_change_password'];

                    $nextPage = 'home';
                    if ((int)$loginResult['must_change_password'] === 1) {
                        $nextPage = 'password';
                    } elseif ($isMaint) {
                        if (core_is_president($rank)) {
                            $nextPage = 'system';
                        } else {
                            $nextPage = 'office';
                        }
                    }

                    header('Location: ' . $basePath . '/' . $nextPage);
                    exit;
                }
            } else {
                $error = (string)$loginResult['error'];
            }
        }
    }
}

$pageTitle = 'ログイン';
$bodyFile = TEMPLATES_DIR . '/auth/login_form.html';
if ($page === 'register') {
    $pageTitle = '新規口座開設申請';
    $bodyFile = TEMPLATES_DIR . '/auth/register_form.html';
}

$errorBlock = '';
if ($error !== '') {
    $errorBlock = '<div class="error">' . core_esc($error) . '</div>';
}

$noticeBlock = '';
if ($notice !== '') {
    $noticeBlock = '<div class="notice">' . core_esc($notice) . '</div>';
}

$bankName = core_esc(core_get_env_text($env, 'BANK_NAME', 'Kingyo'));

$vars = [
    '{{BASE_PATH}}'    => core_esc($basePath),
    '{{BANK_NAME}}'    => $bankName,
    '{{ID_MIN_LEN}}'   => (string)$minLoginIdLen,
    '{{PW_MIN_LEN}}'   => (string)$minPasswordLen,
    '{{CSRF_TOKEN}}'   => core_esc($_SESSION['auth_csrf']),
    '{{ERROR_BLOCK}}'  => $errorBlock,
    '{{NOTICE_BLOCK}}' => $noticeBlock,
];
core_render_layout($env, $pageTitle, '', strtr((string)file_get_contents($bodyFile), $vars), [], [], 'auth-body');
