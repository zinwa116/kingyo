<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/nav.php';
require_once MODULES_DIR . '/core/view.php';
require_once MODULES_DIR . '/api/view_helper.php';

function api_render_mgmt(PDO $pdo, array $env, string $issuedKey, string $error, string $notice): void
{
    $basePath = api_esc(api_get_base_path());
    $csrf = api_esc((string)($_SESSION['api_csrf'] ?? ''));
    $accId = (int)($_SESSION['account_id'] ?? 0);
    $roleRank = 0;

    if ($accId > 0) {
        $stmt = $pdo->prepare('SELECT role_rank FROM accounts WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $accId]);
        $roleRank = (int)$stmt->fetchColumn();
    }

    $stmt = $pdo->prepare('SELECT id, service_name, key_prefix, status, created_at FROM api_keys ORDER BY id DESC LIMIT 200');
    $stmt->execute();
    $keys = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $isStopped = api_is_emergency_stopped($pdo);
    $perf = api_fetch_perf_stats($pdo);

    $issuedHtml = '';
    if ($issuedKey !== '') {
        $issuedHtml = '<div class="notice">'
            . '<p>新しいAPIキーを発行しました（※安全のため一度しか表示されません）</p>'
            . '<div class="row mb-0">'
            . '<code id="issued-api-key-val">' . api_esc($issuedKey) . '</code>'
            . '<button type="button" id="btn-copy-api-key" class="btn-sm">キーをコピー</button>'
            . '</div>'
            . '</div>';
    }

    $errorBlock = '';
    if ($error !== '') {
        $errorBlock = '<div class="error">' . api_esc($error) . '</div>';
    }

    $noticeBlock = '';
    if ($notice !== '') {
        $noticeBlock = '<div class="notice">' . api_esc($notice) . '</div>';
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

    $rawMgmtTpl = api_load_tpl('/api/mgmt.html');

    header('Cache-Control: no-store, no-cache, must-revalidate');
    $bodyVars = [
        '{{BASE_PATH}}'      => $basePath,
        '{{ERROR_BLOCK}}'    => $errorBlock,
        '{{NOTICE_BLOCK}}'   => $noticeBlock,
        '{{ISSUED_BOX}}'     => $issuedHtml,
        '{{STOP_CLASS}}'     => $stopClass,
        '{{STOP_STATUS}}'    => $stopStatus,
        '{{STOP_ACTION}}'    => $stopAction,
        '{{STOP_BTN_CLASS}}' => $stopBtnClass,
        '{{STOP_BTN_LABEL}}' => $stopBtnLabel,
        '{{PERF_COUNT}}'     => (string)$perf['count'],
        '{{PERF_AVG}}'       => (string)$perf['avg_ms'],
        '{{PERF_MAX}}'       => (string)$perf['max_ms'],
        '{{CSRF_TOKEN}}'     => $csrf,
        '{{KEY_ROWS}}'       => api_build_rows_html($rawMgmtTpl, $keys, $csrf, $basePath),
    ];
    $body = strtr(api_extract_block($rawMgmtTpl, 'MGMT_MAIN'), $bodyVars);

    core_render_layout(
        $env,
        '外部連携・API管理',
        core_build_nav($roleRank),
        $body,
        [],
        ['assets/api/api.js']
    );
}
