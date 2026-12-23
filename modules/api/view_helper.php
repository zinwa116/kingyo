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
function api_extract_block(string $template, string $blockName): string
{
    $startMarker = '<!-- ================= [BLOCK: ' . $blockName . '] ここからコピー ================= -->';
    $endMarker = '<!-- ================= [BLOCK: ' . $blockName . '] ここまでコピー ================= -->';
    $startPos = strpos($template, $startMarker);
    if ($startPos === false) {
        return '';
    }
    $contentStart = $startPos + strlen($startMarker);
    $endPos = strpos($template, $endMarker, $contentStart);
    if ($endPos === false) {
        return '';
    }
    return trim(substr($template, $contentStart, $endPos - $contentStart));
}

#[\NoDiscard]
function api_build_rows_html(string $rawMgmtTpl, array $keys, string $csrf, string $basePath): string
{
    if (count($keys) === 0) {
        return '<tr><td colspan="6" class="text-center text-sub">発行済みのAPIキーはありません。</td></tr>';
    }

    $rowTpl = api_extract_block($rawMgmtTpl, 'KEY_ROW');
    $btnTpl = api_extract_block($rawMgmtTpl, 'REVOKE_ACTION');
    $rowsHtml = '';

    foreach ($keys as $key) {
        $keyId = (string)(int)$key['id'];
        $serviceNameEsc = api_esc((string)$key['service_name']);
        $isActive = ($key['status'] === 'active');

        if ($isActive) {
            $statusBadge = '<span class="badge ok">有効</span>';
            $btnVars = [
                '{{BASE_PATH}}'    => $basePath,
                '{{CSRF_TOKEN}}'   => $csrf,
                '{{KEY_ID}}'       => $keyId,
                '{{SERVICE_NAME}}' => $serviceNameEsc,
            ];
            $actionHtml = strtr($btnTpl, $btnVars);
        } else {
            $statusBadge = '<span class="badge err">停止</span>';
            $actionHtml = '-';
        }

        $rowVars = [
            '{{ID}}'           => $keyId,
            '{{SERVICE_NAME}}' => $serviceNameEsc,
            '{{KEY_PREFIX}}'   => api_esc((string)$key['key_prefix']),
            '{{STATUS}}'       => $statusBadge,
            '{{CREATED_AT}}'   => api_esc(substr((string)$key['created_at'], 0, 16)),
            '{{ACTION_HTML}}'  => $actionHtml,
        ];
        $rowsHtml .= strtr($rowTpl, $rowVars);
    }

    return $rowsHtml;
}
