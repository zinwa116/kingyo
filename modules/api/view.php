<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/nav.php';
require_once MODULES_DIR . '/core/view.php';

#[\NoDiscard]
function api_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

#[\NoDiscard]
function api_load_tpl(string $relPath): string
{
    $fullPath = TEMPLATES_DIR . $relPath;
    $content = is_file($fullPath) ? file_get_contents($fullPath) : false;
    if ($content === false) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    return $content;
}

#[\NoDiscard]
function api_build_rows_html(array $keys, string $csrf): string
{
    $rowTpl = api_load_tpl('/api/key_row.html');
    $btnTpl = api_load_tpl('/api/revoke_action.html');
    $count = count($keys);
    $rowsHtml = '';
    $i = 0;
    $isActive = false;
    $actionHtml = '';

    if ($count === 0) {
        return '<tr><td colspan="6" class="table-empty">発行済みのAPIキーはありません。</td></tr>';
    }
    for ($i = 0; $i < $count; $i++) {
        $isActive = ($keys[$i]['status'] === 'active');
        $actionHtml = $isActive ? strtr($btnTpl, ['{{CSRF_TOKEN}}' => $csrf, '{{KEY_ID}}' => (string)(int)$keys[$i]['id']]) : '-';
        $rowsHtml .= strtr($rowTpl, [
            '{{ID}}' => (string)(int)$keys[$i]['id'],
            '{{SERVICE_NAME}}' => api_esc((string)$keys[$i]['service_name']),
            '{{KEY_PREFIX}}' => api_esc((string)$keys[$i]['key_prefix']),
            '{{STATUS}}' => $isActive ? '有効' : '停止',
            '{{CREATED_AT}}' => api_esc(substr((string)$keys[$i]['created_at'], 0, 16)),
            '{{ACTION_HTML}}' => $actionHtml,
        ]);
    }
    return $rowsHtml;
}

function api_render_mgmt(PDO $pdo, array $env, string $issuedKey, string $error, string $notice): void
{
    $csrf = api_esc((string)($_SESSION['api_csrf'] ?? ''));
    $accId = (int)($_SESSION['account_id'] ?? 0);
    $roleRank = 0;
    $sql = 'SELECT role_rank FROM accounts WHERE id = :id LIMIT 1';
    $stmt = null;
    $keys = [];
    $isStopped = false;
    $perf = [];
    $issuedHtml = '';
    $body = '';

    if ($accId > 0) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $accId]);
        $roleRank = (int)$stmt->fetchColumn();
    }
    $sql = 'SELECT id, service_name, key_prefix, status, created_at FROM api_keys ORDER BY id DESC LIMIT 200';
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    $keys = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $isStopped = api_is_emergency_stopped($pdo);
    $perf = api_fetch_perf_stats($pdo);
    $issuedHtml = ($issuedKey !== '') ? '<div class="issued-box"><div>新しいAPIキーを発行しました（※安全のため一度しか表示されません）</div><div class="issued-row"><code id="issued-api-key-val" class="issued-key-text">' . api_esc($issuedKey) . '</code><button type="button" id="btn-copy-api-key" class="btn-approve btn-copy-key">キーをコピー</button></div></div>' : '';

    header('Cache-Control: no-store, no-cache, must-revalidate');
    $body = strtr(api_load_tpl('/api/mgmt.html'), [
        '{{ERROR_BLOCK}}' => $error !== '' ? '<div class="error">' . api_esc($error) . '</div>' : '',
        '{{NOTICE_BLOCK}}' => $notice !== '' ? '<div class="notice">' . api_esc($notice) . '</div>' : '',
        '{{ISSUED_BOX}}' => $issuedHtml,
        '{{STOP_CLASS}}' => $isStopped ? 'status-frozen' : 'status-active',
        '{{STOP_STATUS}}' => $isStopped ? '緊急メンテナンス中（全業務停止）' : '通常営業中（全業務受付可）',
        '{{STOP_ACTION}}' => $isStopped ? 'emergency_resume' : 'emergency_stop',
        '{{STOP_BTN_CLASS}}' => $isStopped ? 'btn-resume' : 'btn-emergency',
        '{{STOP_BTN_LABEL}}' => $isStopped ? '緊急メンテナンスを解除する' : '銀行を緊急メンテナンスにする',
        '{{PERF_COUNT}}' => (string)$perf['count'],
        '{{PERF_AVG}}' => (string)$perf['avg_ms'],
        '{{PERF_MAX}}' => (string)$perf['max_ms'],
        '{{CSRF_TOKEN}}' => $csrf,
        '{{KEY_ROWS}}' => api_build_rows_html($keys, $csrf),
    ]);
    core_render_layout($env, '外部連携・API管理室', core_build_nav($roleRank), $body . '<script src="{{BASE_PATH}}/assets/api/api.js?v=1"></script>', ['assets/api/api.css?v=1']);
}

