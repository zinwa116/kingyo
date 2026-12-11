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
$basePath = ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;
$accountId = (int)($_SESSION['account_id'] ?? 0);
$meStmt = $pdo->prepare('SELECT role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1');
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

$isStopped = api_is_emergency_stopped($pdo) || is_file($maintLockFile);
$isEventOpen = is_file($eventLockFile);
$csrfEsc = htmlspecialchars($_SESSION['sys_csrf'], ENT_QUOTES, 'UTF-8');
$unit = core_get_currency_unit($env);
$bankCode = core_get_bank_code($env);
$isCentral = ($bankCode === '0000');
$hasCentralKey = trim((string)($env['CENTRAL_BANK_API_KEY'] ?? '')) !== '';

$leaveHtml = '';
if (!$isCentral) {
    $leaveHtml = '<form method="post" class="mt-1" data-confirm="中央銀行から脱退し、銀行コードを 0000 に戻しますか？（通貨の新規発行が再び可能になります）">'
        . '<input type="hidden" name="csrf_token" value="' . $csrfEsc . '">'
        . '<input type="hidden" name="action" value="bank_leave_central">'
        . '<button type="submit" class="btn-danger">中央銀行から脱退する（0000に戻す）</button>'
        . '</form>';
}

$tipRaw = strtolower(trim((string)($env['ENABLE_TIP'] ?? 'true')));
$tipEnabled = !in_array($tipRaw, ['false', '0', 'off', 'no'], true);

$bankVars = [
    '{{BANK_MODE_CLASS}}'         => $isCentral ? 'status-active' : 'status-frozen',
    '{{BANK_MODE_LABEL}}'         => $isCentral ? '単独・中央銀行モード（0000）' : ('中央銀行加盟中（銀行コード: ' . $bankCode . '）'),
    '{{CSRF_TOKEN}}'              => $csrfEsc,
    '{{BANK_CODE}}'               => htmlspecialchars($bankCode, ENT_QUOTES, 'UTF-8'),
    '{{CENTRAL_BANK_URL}}'        => htmlspecialchars((string)($env['CENTRAL_BANK_URL'] ?? ''), ENT_QUOTES, 'UTF-8'),
    '{{CENTRAL_KEY_STATUS}}'      => $hasCentralKey ? '設定済み' : '未設定',
    '{{CENTRAL_KEY_PLACEHOLDER}}' => $hasCentralKey ? '変更する場合のみ新しいAPIキーを入力' : '中央銀行から発行されたAPIキーを入力',
    '{{BANK_NAME}}'               => htmlspecialchars($env['BANK_NAME'], ENT_QUOTES, 'UTF-8'),
    '{{BANK_SUBTITLE}}'           => htmlspecialchars($env['BANK_SUBTITLE'], ENT_QUOTES, 'UTF-8'),
    '{{CURRENCY_UNIT}}'           => htmlspecialchars($unit, ENT_QUOTES, 'UTF-8'),
    '{{MIN_LOGIN_ID_LEN}}'        => (string)max(1, min(32, (int)($env['MIN_LOGIN_ID_LEN'] ?? 4))),
    '{{MIN_PASSWORD_LEN}}'        => (string)max(1, min(32, (int)($env['MIN_PASSWORD_LEN'] ?? 6))),
    '{{TIP_CHECKED}}'             => $tipEnabled ? 'checked' : '',
    '{{LEAVE_CENTRAL_BLOCK}}'     => $leaveHtml,
];
$bankCard = strtr((string)file_get_contents(TEMPLATES_DIR . '/system/bank_settings_card.html'), $bankVars);

$vars = [
    '{{ERROR_BLOCK}}'         => ($error !== '') ? '<div class="error">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '',
    '{{NOTICE_BLOCK}}'        => ($notice !== '') ? '<div class="notice">' . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') . '</div>' : '',
    '{{BANK_SETTINGS_BLOCK}}' => $bankCard,
    '{{STOP_CLASS}}'          => $isStopped ? 'status-frozen' : 'status-active',
    '{{STOP_STATUS}}'         => $isStopped ? '緊急メンテナンス中（全業務停止）' : '通常営業中（全業務受付可）',
    '{{STOP_ACTION}}'         => $isStopped ? 'emergency_resume' : 'emergency_stop',
    '{{STOP_BTN_CLASS}}'      => $isStopped ? '' : 'btn-danger',
    '{{STOP_BTN_LABEL}}'      => $isStopped ? '緊急メンテナンスを解除する' : '銀行を緊急メンテナンスにする',
    '{{EVENT_CLASS}}'         => $isEventOpen ? 'status-frozen' : 'status-active',
    '{{EVENT_STATUS}}'        => $isEventOpen ? '制限解除中（共用Wi-Fi・共有端末向け）' : '通常セキュリティ（IP制限有効）',
    '{{EVENT_ACTION}}'        => $isEventOpen ? 'event_close' : 'event_open',
    '{{EVENT_BTN_CLASS}}'     => $isEventOpen ? 'btn-sub' : '',
    '{{EVENT_BTN_LABEL}}'     => $isEventOpen ? 'ログイン制限解除を終了して通常に戻す' : 'ログイン制限を解除する',
    '{{CURRENCY_UNIT}}'       => htmlspecialchars($unit, ENT_QUOTES, 'UTF-8'),
    '{{RANK_ROWS}}'           => system_build_rank_rows_html($csrfEsc, $unit),
    '{{CSRF_TOKEN}}'          => $csrfEsc,
];
$body = strtr((string)file_get_contents(TEMPLATES_DIR . '/system/control.html'), $vars);

$extraCss = [
    'assets/bank/badges.css?v=1',
    'assets/system/system.css?v=1',
];
core_render_layout($env, 'システム制御', core_build_nav($myRank), $body, $extraCss);
