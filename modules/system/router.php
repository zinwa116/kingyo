<?php
declare(strict_types=1);

if (!defined('MODULES_DIR') || !isset($page)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/env.php';
require_once MODULES_DIR . '/core/db.php';
require_once MODULES_DIR . '/core/ranks.php';
require_once MODULES_DIR . '/core/nav.php';
require_once MODULES_DIR . '/core/view.php';
require_once MODULES_DIR . '/api/metrics.php';

$env = core_load_env(ROOT_DIR . '/.env');
$pdo = core_connect_db($env);
api_ensure_metrics_schema($pdo);

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;
$accountId = (int)($_SESSION['account_id'] ?? 0);
$sqlMe = 'SELECT role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1';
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
if (!core_is_president($myRank)) {
    header('Location: ' . $basePath . '/home');
    exit;
}

if (!isset($_SESSION['sys_csrf']) || !is_string($_SESSION['sys_csrf'])) {
    $_SESSION['sys_csrf'] = bin2hex(random_bytes(32));
}
$maintLockFile = STORAGE_DIR . '/maintenance.lock';
$eventLockFile = STORAGE_DIR . '/event_open.lock';
$error = '';
$notice = is_string($_SESSION['sys_flash_notice'] ?? null) ? $_SESSION['sys_flash_notice'] : '';
unset($_SESSION['sys_flash_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    $action = (string)($_POST['action'] ?? '');
    if (!hash_equals($_SESSION['sys_csrf'], $token)) {
        http_response_code(403);
        $error = 'セキュリティトークンが無効です。ページを再読み込みしてください。';
    } elseif ($action === 'emergency_stop') {
        if (file_put_contents($maintLockFile, date('c'), LOCK_EX) === false) {
            $error = 'ロックファイル（maintenance.lock）の作成に失敗しました。storage権限を確認してください。';
        } else {
            api_set_emergency_stop($pdo, true);
            $_SESSION['sys_flash_notice'] = '緊急メンテナンスモードを有効化しました。一般利用および全APIを即時遮断しています。';
        }
    } elseif ($action === 'emergency_resume') {
        if (is_file($maintLockFile) && !unlink($maintLockFile)) {
            $error = 'ロックファイル（maintenance.lock）の削除に失敗しました。storage権限を確認してください。';
        } else {
            api_set_emergency_stop($pdo, false);
            $_SESSION['sys_flash_notice'] = '緊急メンテナンスモードを解除し、システム全体の稼働を再開しました。';
        }
    } elseif ($action === 'event_open') {
        if (file_put_contents($eventLockFile, date('c'), LOCK_EX) === false) {
            $error = 'ロックファイル（event_open.lock）の作成に失敗しました。storage権限を確認してください。';
        } else {
            $_SESSION['sys_flash_notice'] = 'イベント制限解除モードを有効にしました。共有Wi-Fiからの連続登録・ログイン制限を解除しています。';
        }
    } elseif ($action === 'event_close') {
        if (is_file($eventLockFile) && !unlink($eventLockFile)) {
            $error = 'ロックファイル（event_open.lock）の削除に失敗しました。storage権限を確認してください。';
        } else {
            $_SESSION['sys_flash_notice'] = 'イベント制限解除モードを終了し、通常のセキュリティ制限に戻しました。';
        }
    } else {
        $error = '不正な操作リクエストです。';
    }
    if ($error === '') {
        $_SESSION['sys_csrf'] = bin2hex(random_bytes(32));
        header('Location: ' . $basePath . '/system');
        exit;
    }
}

$isStopped = api_is_emergency_stopped($pdo) || is_file($maintLockFile);
$isEventOpen = is_file($eventLockFile);
$vars = [
    '{{ERROR_BLOCK}}' => $error !== '' ? '<div class="error">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '',
    '{{NOTICE_BLOCK}}' => $notice !== '' ? '<div class="notice">' . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') . '</div>' : '',
    '{{STOP_CLASS}}' => $isStopped ? 'status-frozen' : 'status-active',
    '{{STOP_STATUS}}' => $isStopped ? '緊急メンテナンス中（全業務停止）' : '通常営業中（全業務受付可）',
    '{{STOP_ACTION}}' => $isStopped ? 'emergency_resume' : 'emergency_stop',
    '{{STOP_BTN_CLASS}}' => $isStopped ? 'btn-resume' : 'btn-emergency',
    '{{STOP_BTN_LABEL}}' => $isStopped ? '緊急メンテナンスを解除する' : '銀行を緊急メンテナンスにする',
    '{{EVENT_CLASS}}' => $isEventOpen ? 'status-frozen' : 'status-active',
    '{{EVENT_STATUS}}' => $isEventOpen ? '制限解除中（イベント会場モード）' : '通常セキュリティ（IP制限有効）',
    '{{EVENT_ACTION}}' => $isEventOpen ? 'event_close' : 'event_open',
    '{{EVENT_BTN_CLASS}}' => $isEventOpen ? 'btn-sub' : 'btn-primary',
    '{{EVENT_BTN_LABEL}}' => $isEventOpen ? '制限解除を終了して通常に戻す' : 'イベント用に登録・ログイン制限を解除する',
    '{{CSRF_TOKEN}}' => htmlspecialchars($_SESSION['sys_csrf'], ENT_QUOTES, 'UTF-8'),
];
core_render_layout($env, 'システム制御室', core_build_nav($myRank), str_replace(array_keys($vars), array_values($vars), (string)file_get_contents(TEMPLATES_DIR . '/system/control.html')));
