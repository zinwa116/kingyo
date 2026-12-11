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
require_once MODULES_DIR . '/bootstrap/service.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;
$rootUrl = $basePath . '/';
$lockFile = STORAGE_DIR . '/bootstrap.lock';

if (is_file($lockFile) && !isset($_SESSION['bootstrap_done'])) {
    header('Location: ' . $rootUrl);
    exit;
}

if (!isset($_SESSION['bootstrap_csrf']) || !is_string($_SESSION['bootstrap_csrf'])) {
    $_SESSION['bootstrap_csrf'] = bin2hex(random_bytes(32));
}

$env = core_load_env(ROOT_DIR . '/.env');
$bankName = isset($env['BANK_NAME']) && is_string($env['BANK_NAME']) && $env['BANK_NAME'] !== '' ? $env['BANK_NAME'] : 'Kingyo';
$isTestMode = (($env['APP_ENV'] ?? '') === 'local');
$testModeBanner = $isTestMode ? '<div class="notice">【テストモード中】ID4文字以上・パスワード6文字以上で登録可能</div>' : '';
$loginIdMinLen = $isTestMode ? '4' : '8';
$passwordMinLen = $isTestMode ? '6' : '12';
$nicknameValue = '';
$loginIdValue = '';
$errorBlock = '';
$successBlock = '';

if (isset($_SESSION['bootstrap_done']) && is_array($_SESSION['bootstrap_done'])) {
    $done = $_SESSION['bootstrap_done'];
    unset($_SESSION['bootstrap_done']);
    $safeId = htmlspecialchars((string)($done['account_id'] ?? ''), ENT_QUOTES, 'UTF-8');
    $safeNick = htmlspecialchars((string)($done['nickname'] ?? ''), ENT_QUOTES, 'UTF-8');
    $safeHash = htmlspecialchars((string)($done['genesis_hash'] ?? ''), ENT_QUOTES, 'UTF-8');
    $successBlock = '<h2>初期セットアップが完了しました</h2>'
        . '<div class="notice"><p>頭取アカウント（口座番号: <strong>' . $safeId . '</strong> / ニックネーム: <strong>' . $safeNick . '</strong>）および初期総発行枠（1,000,000円）が確定し、ブートストラップはロックされました。</p>'
        . '<div class="hash-box">Genesis Hash: ' . $safeHash . '</div></div>'
        . '<div class="auth-switch"><a href="' . htmlspecialchars($rootUrl, ENT_QUOTES, 'UTF-8') . '" class="auth-switch-link">ログイン画面へ進む</a></div>';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!hash_equals($_SESSION['bootstrap_csrf'], $postedToken)) {
        $_SESSION['bootstrap_csrf'] = bin2hex(random_bytes(32));
        http_response_code(403);
        $errorBlock = '<div class="error">画面の有効期限が切れました。お手数ですがもう一度入力して送信してください。</div>';
    } else {
        $nicknameValue = isset($_POST['nickname']) && is_string($_POST['nickname']) ? trim($_POST['nickname']) : '';
        $loginIdValue = isset($_POST['login_id']) && is_string($_POST['login_id']) ? trim($_POST['login_id']) : '';
        $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
        $passwordConfirm = isset($_POST['password_confirm']) && is_string($_POST['password_confirm']) ? $_POST['password_confirm'] : '';
        $errors = array_values(bootstrap_validate_president_input($nicknameValue, $loginIdValue, $password, $passwordConfirm, $isTestMode));
        if (count($errors) > 0) {
            $itemsHtml = '';
            for ($i = 0; $i < count($errors); $i++) {
                $itemsHtml .= '<li>' . htmlspecialchars($errors[$i], ENT_QUOTES, 'UTF-8') . '</li>';
            }
            $errorBlock = '<div class="error"><ul>' . $itemsHtml . '</ul></div>';
        } else {
            try {
                $pdo = core_connect_db($env);
                $result = bootstrap_execute_setup($pdo, $nicknameValue, $loginIdValue, $password, $lockFile);
                unset($_SESSION['bootstrap_csrf']);
                $_SESSION['bootstrap_done'] = $result;
                header('Location: ' . $rootUrl);
                exit;
            } catch (Throwable $e) {
                http_response_code(500);
                $detail = $isTestMode ? ('<br>詳細: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')) : '';
                $errorBlock = '<div class="error">システム初期化処理中にエラーが発生しました。環境設定またはデータベース状態を確認してください。' . $detail . '</div>';
            }
        }
    }
}

$safeRoot = htmlspecialchars($rootUrl, ENT_QUOTES, 'UTF-8');
$formHtml = '<p class="note-text">初期システム構築（頭取アカウント作成）</p><form method="POST" action="' . $safeRoot . '" autocomplete="off">'
    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['bootstrap_csrf'] ?? '', ENT_QUOTES, 'UTF-8') . '">'
    . '<div class="help-row"><label for="nickname">表示用ニックネーム</label><details class="help-tip"><summary>？</summary><p>1〜32文字。画面表示や送金確認時に使う呼び名です（本名・個人情報は入力しないでください）。</p></details></div>'
    . '<input type="text" id="nickname" name="nickname" value="' . htmlspecialchars($nicknameValue, ENT_QUOTES, 'UTF-8') . '" required maxlength="32" placeholder="例: 頭取太郎">'
    . '<div class="help-row"><label for="login_id">ログインID（非公開）</label><details class="help-tip"><summary>？</summary><p>半角英数字と「_」「-」で' . $loginIdMinLen . '〜32文字。ログイン認証専用で他者には非公開です。</p></details></div>'
    . '<input type="text" id="login_id" name="login_id" value="' . htmlspecialchars($loginIdValue, ENT_QUOTES, 'UTF-8') . '" required minlength="' . $loginIdMinLen . '" maxlength="32" placeholder="例: president_admin01">'
    . '<div class="help-row"><label for="password">頭取パスワード</label><details class="help-tip"><summary>？</summary><p>' . $passwordMinLen . '文字以上で設定してください。</p></details></div>'
    . '<input type="password" id="password" name="password" required minlength="' . $passwordMinLen . '" placeholder="' . $passwordMinLen . '文字以上で入力">'
    . '<label for="password_confirm">パスワード（確認用）</label><input type="password" id="password_confirm" name="password_confirm" required minlength="' . $passwordMinLen . '" placeholder="確認のため再入力">'
    . '<button type="submit" class="btn-primary">初期セットアップを実行してロックする</button></form>';

$vars = ['{{BANK_NAME}}' => htmlspecialchars($bankName, ENT_QUOTES, 'UTF-8'), '{{TEST_MODE_BANNER}}' => $testModeBanner, '{{ERROR_BLOCK}}' => $errorBlock, '{{FORM_OR_SUCCESS}}' => $successBlock !== '' ? $successBlock : $formHtml];
core_render_layout($env, '初期システム構築', '', str_replace(array_keys($vars), array_values($vars), (string)file_get_contents(TEMPLATES_DIR . '/bootstrap/setup_form.html')), ['assets/bootstrap/bootstrap.css?v=1']);
