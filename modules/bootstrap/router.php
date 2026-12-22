<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/env.php';
require_once MODULES_DIR . '/core/db.php';
require_once MODULES_DIR . '/core/view.php';
require_once MODULES_DIR . '/bootstrap/ddl.php';
require_once MODULES_DIR . '/bootstrap/db_step.php';
require_once MODULES_DIR . '/bootstrap/service.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = $scriptDir;
if ($scriptDir === '' || $scriptDir === '/') {
    $basePath = '';
}
$rootUrl = $basePath . '/';
$lockFile = STORAGE_DIR . '/bootstrap.lock';

if (is_file($lockFile) && !isset($_SESSION['bootstrap_done'])) {
    header('Location: ' . $rootUrl);
    exit;
}

if (!isset($_SESSION['bootstrap_csrf']) || !is_string($_SESSION['bootstrap_csrf'])) {
    $_SESSION['bootstrap_csrf'] = bin2hex(random_bytes(32));
}

$env = core_load_settings(true);
$basePathEsc = htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8');
$bankNameEsc = htmlspecialchars((string)$env['BANK_NAME'], ENT_QUOTES, 'UTF-8');
$errorBlock = '';
$body = '';

if (isset($_SESSION['bootstrap_done']) && is_array($_SESSION['bootstrap_done'])) {
    $done = $_SESSION['bootstrap_done'];
    unset($_SESSION['bootstrap_done']);
    $doneVars = [
        '{{BASE_PATH}}'     => $basePathEsc,
        '{{BANK_NAME}}'     => $bankNameEsc,
        '{{ACCOUNT_ID}}'    => htmlspecialchars((string)($done['account_id'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '{{NICKNAME}}'      => htmlspecialchars((string)($done['nickname'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '{{CURRENCY_UNIT}}' => htmlspecialchars(core_get_currency_unit($env), ENT_QUOTES, 'UTF-8'),
        '{{GENESIS_HASH}}'  => htmlspecialchars((string)($done['genesis_hash'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '{{LOGIN_URL}}'     => htmlspecialchars($rootUrl, ENT_QUOTES, 'UTF-8'),
    ];
    $body = strtr((string)file_get_contents(TEMPLATES_DIR . '/bootstrap/setup_done.html'), $doneVars);
} else {
    $dbReady = ($env['DB_NAME'] !== '' && $env['DB_USER'] !== '' && ($_GET['step'] ?? '') !== 'db');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $postedToken = '';
        if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
            $postedToken = $_POST['csrf_token'];
        }
        if (!hash_equals($_SESSION['bootstrap_csrf'], $postedToken)) {
            $_SESSION['bootstrap_csrf'] = bin2hex(random_bytes(32));
            http_response_code(403);
            $errorBlock = '<div class="error">画面の有効期限が切れました。もう一度送信してください。</div>';
        } elseif (($_POST['step'] ?? '') === 'db') {
            $dbErr = bootstrap_handle_db_step($_POST);
            if ($dbErr !== '') {
                $errorBlock = '<div class="error">' . htmlspecialchars($dbErr, ENT_QUOTES, 'UTF-8') . '</div>';
                $dbReady = false;
            } else {
                header('Location: ' . $rootUrl);
                exit;
            }
        } else {
            $bName = trim((string)($_POST['bank_name'] ?? 'Kingyo'));
            $cUnit = trim((string)($_POST['currency_unit'] ?? '円'));
            $nick = trim((string)($_POST['nickname'] ?? ''));
            $lid = trim((string)($_POST['login_id'] ?? ''));
            $pw = (string)($_POST['password'] ?? '');
            $pwc = (string)($_POST['password_confirm'] ?? '');

            $errs = bootstrap_validate_president_input($nick, $lid, $pw, $pwc, (int)$env['MIN_LOGIN_ID_LEN'], (int)$env['MIN_PASSWORD_LEN']);
            if ($bName === '' || mb_strlen($bName, 'UTF-8') > 40 || $cUnit === '' || mb_strlen($cUnit, 'UTF-8') > 10) {
                $errs[] = '銀行名（40文字以内）と通貨単位（10文字以内）を入力してください。';
            }

            if (count($errs) > 0) {
                $listHtml = '';
                foreach ($errs as $errItem) {
                    $listHtml .= '<li>' . htmlspecialchars($errItem, ENT_QUOTES, 'UTF-8') . '</li>';
                }
                $errorBlock = '<div class="error"><ul>' . $listHtml . '</ul></div>';
            } else {
                try {
                    core_save_settings(['BANK_NAME' => $bName, 'CURRENCY_UNIT' => $cUnit]);
                    $env = core_load_settings(true);
                    $result = bootstrap_execute_setup(core_connect_db($env), $nick, $lid, $pw, $lockFile);
                    unset($_SESSION['bootstrap_csrf']);
                    $_SESSION['bootstrap_done'] = $result;
                    header('Location: ' . $rootUrl);
                    exit;
                } catch (Throwable $e) {
                    http_response_code(500);
                    $errorBlock = '<div class="error">システム初期化処理中にエラーが発生しました。DB状態を確認してください。</div>';
                }
            }
        }
    }

    $csrf = htmlspecialchars((string)($_SESSION['bootstrap_csrf'] ?? ''), ENT_QUOTES, 'UTF-8');
    if (!$dbReady) {
        $dbVars = [
            '{{BASE_PATH}}'   => $basePathEsc,
            '{{BANK_NAME}}'   => $bankNameEsc,
            '{{ERROR_BLOCK}}' => $errorBlock,
            '{{ACTION_URL}}'  => htmlspecialchars($rootUrl, ENT_QUOTES, 'UTF-8'),
            '{{CSRF_TOKEN}}'  => $csrf,
            '{{DB_HOST}}'     => htmlspecialchars((string)($_POST['db_host'] ?? $env['DB_HOST']), ENT_QUOTES, 'UTF-8'),
            '{{DB_PORT}}'     => htmlspecialchars((string)($_POST['db_port'] ?? $env['DB_PORT']), ENT_QUOTES, 'UTF-8'),
            '{{DB_NAME}}'     => htmlspecialchars((string)($_POST['db_name'] ?? $env['DB_NAME']), ENT_QUOTES, 'UTF-8'),
            '{{DB_USER}}'     => htmlspecialchars((string)($_POST['db_user'] ?? $env['DB_USER']), ENT_QUOTES, 'UTF-8'),
            '{{DB_PASS}}'     => htmlspecialchars((string)($_POST['db_pass'] ?? $env['DB_PASS']), ENT_QUOTES, 'UTF-8'),
        ];
        $body = strtr((string)file_get_contents(TEMPLATES_DIR . '/bootstrap/setup_db.html'), $dbVars);
    } else {
        $fieldBankName = (string)($_POST['bank_name'] ?? $env['BANK_NAME']);
        $fieldVars = [
            '{{BASE_PATH}}'     => $basePathEsc,
            '{{BANK_NAME}}'     => htmlspecialchars($fieldBankName, ENT_QUOTES, 'UTF-8'),
            '{{ERROR_BLOCK}}'   => $errorBlock,
            '{{ACTION_URL}}'    => htmlspecialchars($rootUrl, ENT_QUOTES, 'UTF-8'),
            '{{CSRF_TOKEN}}'    => $csrf,
            '{{CURRENCY_UNIT}}' => htmlspecialchars((string)($_POST['currency_unit'] ?? $env['CURRENCY_UNIT']), ENT_QUOTES, 'UTF-8'),
            '{{NICKNAME}}'      => htmlspecialchars((string)($_POST['nickname'] ?? ''), ENT_QUOTES, 'UTF-8'),
            '{{LOGIN_ID}}'      => htmlspecialchars((string)($_POST['login_id'] ?? ''), ENT_QUOTES, 'UTF-8'),
            '{{ID_MIN_LEN}}'    => (string)$env['MIN_LOGIN_ID_LEN'],
            '{{PW_MIN_LEN}}'    => (string)$env['MIN_PASSWORD_LEN'],
            '{{BACK_DB_URL}}'   => htmlspecialchars($rootUrl . '?step=db', ENT_QUOTES, 'UTF-8'),
        ];
        $body = strtr((string)file_get_contents(TEMPLATES_DIR . '/bootstrap/setup_fields.html'), $fieldVars);
    }
}

core_render_layout($env, '初期システム構築', '', $body, [], [], 'auth-body');
