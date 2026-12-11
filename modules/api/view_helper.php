<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function api_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

#[\NoDiscard]
function api_get_base_path(): string
{
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    if ($scriptDir === '' || $scriptDir === '/') {
        return '';
    }
    return $scriptDir;
}

#[\NoDiscard]
function api_load_tpl(string $relPath): string
{
    $fullPath = TEMPLATES_DIR . $relPath;
    if (!is_file($fullPath)) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    $content = file_get_contents($fullPath);
    if ($content === false) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    return $content;
}

#[\NoDiscard]
function api_build_rows_html(array $keys, string $csrf, string $basePath): string
{
    if (count($keys) === 0) {
        return '<tr><td colspan="6" class="table-empty">発行済みのAPIキーはありません。</td></tr>';
    }

    $rowTpl = api_load_tpl('/api/key_row.html');
    $btnTpl = api_load_tpl('/api/revoke_action.html');
    $rowsHtml = '';

    foreach ($keys as $key) {
        $keyId = (string)(int)$key['id'];
        $isActive = ($key['status'] === 'active');

        if ($isActive) {
            $statusLabel = '有効';
            $btnVars = [
                '{{BASE_PATH}}'  => $basePath,
                '{{CSRF_TOKEN}}' => $csrf,
                '{{KEY_ID}}'     => $keyId,
            ];
            $actionHtml = strtr($btnTpl, $btnVars);
        } else {
            $statusLabel = '停止';
            $actionHtml = '-';
        }

        $rowVars = [
            '{{ID}}'           => $keyId,
            '{{SERVICE_NAME}}' => api_esc((string)$key['service_name']),
            '{{KEY_PREFIX}}'   => api_esc((string)$key['key_prefix']),
            '{{STATUS}}'       => $statusLabel,
            '{{CREATED_AT}}'   => api_esc(substr((string)$key['created_at'], 0, 16)),
            '{{ACTION_HTML}}'  => $actionHtml,
        ];
        $rowsHtml .= strtr($rowTpl, $rowVars);
    }

    return $rowsHtml;
}
