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
require_once MODULES_DIR . '/system/service.php';
require_once MODULES_DIR . '/system/bank_settings_service.php';
require_once MODULES_DIR . '/system/rank_service.php';
require_once MODULES_DIR . '/system/rank_view.php';

$env = core_load_env();
$pdo = core_connect_db($env);
api_ensure_metrics_schema($pdo);

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = $scriptDir;
if ($scriptDir === '' || $scriptDir === '/') {
    $basePath = '';
}
$accountId = (int)($_SESSION['account_id'] ?? 0);
$meStmt = $pdo->prepare('SELECT role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1');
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
$notice = '';
if (isset($_SESSION['sys_flash_notice']) && is_string($_SESSION['sys_flash_notice'])) {
    $notice = $_SESSION['sys_flash_notice'];
}
unset($_SESSION['sys_flash_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $token = $_POST['csrf_token'];
    }
    if (!hash_equals($_SESSION['sys_csrf'], $token)) {
        http_response_code(403);
        $error = 'セキュリティトークンが無効です。ページを再読み込みしてください。';
    } else {
        $act = (string)($_POST['action'] ?? '');
        if (str_starts_with($act, 'rank_')) {
            $res = system_handle_rank_post($pdo, $act, $_POST);
        } elseif (str_starts_with($act, 'bank_')) {
            $res = system_handle_bank_settings_post($act, $_POST);
        } else {
            $res = system_handle_post($pdo, $act, $maintLockFile, $eventLockFile);
        }

        $error = $res['error'];
        if ($error === '') {
            $_SESSION['sys_flash_notice'] = $res['notice'];
            $_SESSION['sys_csrf'] = bin2hex(random_bytes(32));
            header('Location: ' . $basePath . '/system');
            exit;
        }
    }
}

$rawControlTpl = system_load_tpl('/system/control.html');
$isStopped = api_is_emergency_stopped($pdo) || is_file($maintLockFile);
$isEventOpen = is_file($eventLockFile);
$csrfEsc = system_esc($_SESSION['sys_csrf']);
$unit = core_get_currency_unit($env);
$bankCode = core_get_bank_code($env);
$isCentral = ($bankCode === '0000');
$hasCentralKey = trim((string)($env['CENTRAL_BANK_API_KEY'] ?? '')) !== '';

$leaveHtml = '';
if (!$isCentral) {
    $leaveHtml = strtr(
        system_extract_block($rawControlTpl, 'LEAVE_CENTRAL_FORM'),
        ['{{CSRF_TOKEN}}' => $csrfEsc]
    );
}

$tipRaw = strtolower(trim((string)($env['ENABLE_TIP'] ?? 'true')));
$tipEnabled = !in_array($tipRaw, ['false', '0', 'off', 'no'], true);

if ($isCentral) {
    $bankModeClass = 'ok';
    $bankModeLabel = '単独・中央銀行モード（0000）';
} else {
    $bankModeClass = 'err';
    $bankModeLabel = '中央銀行加盟中（銀行コード: ' . $bankCode . '）';
}

if ($hasCentralKey) {
    $centralKeyStatus = '設定済み';
    $centralKeyPlaceholder = '変更する場合のみ新しいAPIキーを入力';
} else {
    $centralKeyStatus = '未設定';
    $centralKeyPlaceholder = '中央銀行から発行されたAPIキーを入力';
}

$tipChecked = '';
if ($tipEnabled) {
    $tipChecked = 'checked';
}

$bankVars = [
    '{{BANK_MODE_CLASS}}'         => $bankModeClass,
    '{{BANK_MODE_LABEL}}'         => $bankModeLabel,
    '{{CSRF_TOKEN}}'              => $csrfEsc,
    '{{BANK_CODE}}'               => system_esc($bankCode),
    '{{CENTRAL_BANK_URL}}'        => system_esc((string)($env['CENTRAL_BANK_URL'] ?? '')),
    '{{CENTRAL_KEY_STATUS}}'      => $centralKeyStatus,
    '{{CENTRAL_KEY_PLACEHOLDER}}' => $centralKeyPlaceholder,
    '{{BANK_NAME}}'               => system_esc((string)$env['BANK_NAME']),
    '{{BANK_SUBTITLE}}'           => system_esc((string)$env['BANK_SUBTITLE']),
    '{{CURRENCY_UNIT}}'           => system_esc($unit),
    '{{MIN_LOGIN_ID_LEN}}'        => (string)max(1, min(32, (int)($env['MIN_LOGIN_ID_LEN'] ?? 4))),
    '{{MIN_PASSWORD_LEN}}'        => (string)max(1, min(32, (int)($env['MIN_PASSWORD_LEN'] ?? 6))),
    '{{TIP_CHECKED}}'             => $tipChecked,
    '{{LEAVE_CENTRAL_BLOCK}}'     => $leaveHtml,
];
$bankCard = strtr(system_extract_block($rawControlTpl, 'BANK_SETTINGS_CARD'), $bankVars);

$errorBlock = '';
if ($error !== '') {
    $errorBlock = '<div class="error">' . system_esc($error) . '</div>';
}

$noticeBlock = '';
if ($notice !== '') {
    $noticeBlock = '<div class="notice">' . system_esc($notice) . '</div>';
}

if ($isStopped) {
    $stopClass = 'err';
    $stopStatus = '緊急メンテナンス中（全業務停止）';
    $stopAction = 'emergency_resume';
    $stopBtnClass = '';
    $stopBtnLabel = '緊急メンテナンスを解除する';
} else {
    $stopClass = 'ok';
    $stopStatus = '通常営業中（全業務受付可）';
    $stopAction = 'emergency_stop';
    $stopBtnClass = 'btn-danger';
    $stopBtnLabel = '銀行を緊急メンテナンスにする';
}

if ($isEventOpen) {
    $eventClass = 'err';
    $eventStatus = '制限解除中（共用Wi-Fi・共有端末向け）';
    $eventAction = 'event_close';
    $eventBtnClass = 'btn-sub';
    $eventBtnLabel = 'ログイン制限解除を終了して通常に戻す';
} else {
    $eventClass = 'ok';
    $eventStatus = '通常セキュリティ（IP制限有効）';
    $eventAction = 'event_open';
    $eventBtnClass = '';
    $eventBtnLabel = 'ログイン制限を解除する';
}

$vars = [
    '{{ERROR_BLOCK}}'         => $errorBlock,
    '{{NOTICE_BLOCK}}'        => $noticeBlock,
    '{{BANK_SETTINGS_BLOCK}}' => $bankCard,
    '{{STOP_CLASS}}'          => $stopClass,
    '{{STOP_STATUS}}'         => $stopStatus,
    '{{STOP_ACTION}}'         => $stopAction,
    '{{STOP_BTN_CLASS}}'      => $stopBtnClass,
    '{{STOP_BTN_LABEL}}'      => $stopBtnLabel,
    '{{EVENT_CLASS}}'         => $eventClass,
    '{{EVENT_STATUS}}'        => $eventStatus,
    '{{EVENT_ACTION}}'        => $eventAction,
    '{{EVENT_BTN_CLASS}}'     => $eventBtnClass,
    '{{EVENT_BTN_LABEL}}'     => $eventBtnLabel,
    '{{CURRENCY_UNIT}}'       => system_esc($unit),
    '{{RANK_ROWS}}'           => system_build_rank_rows_html($rawControlTpl, $csrfEsc, $unit),
    '{{CSRF_TOKEN}}'          => $csrfEsc,
];
$body = strtr(system_extract_block($rawControlTpl, 'CONTROL_MAIN'), $vars);

core_render_layout($env, 'システム制御', core_build_nav($myRank), $body, []);

