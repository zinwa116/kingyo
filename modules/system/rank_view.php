<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function system_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

#[\NoDiscard]
function system_load_tpl(string $relPath): string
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
function system_extract_block(string $template, string $blockName): string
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
function system_role_zone_label(int $rv): string
{
    if ($rv < 0) {
        return '制限';
    }
    if ($rv < 100) {
        return '一般顧客';
    }
    if ($rv < 200) {
        return '窓口補助';
    }
    if ($rv < 1000) {
        return '行員・管理';
    }
    return '最高権限';
}

#[\NoDiscard]
function system_build_rank_rows_html(string $rawControlTpl, string $csrfEsc, string $currencyUnit): string
{
    $rowTpl = system_extract_block($rawControlTpl, 'RANK_ROW');
    $delFormTpl = system_extract_block($rawControlTpl, 'RANK_DELETE_FORM');
    $protected = system_rank_protected_keys();
    $html = '';

    foreach (core_get_rank_definitions(true) as $rankKey => $def) {
        $rv = (int)$rankKey;
        $labelEsc = system_esc((string)$def['label']);

        if (in_array($rv, $protected, true)) {
            $delBtn = '<span class="text-sub">基本枠</span>';
        } else {
            $delVars = [
                '{{CSRF_TOKEN}}' => $csrfEsc,
                '{{RANK_VALUE}}' => (string)$rv,
                '{{LABEL}}'      => $labelEsc,
            ];
            $delBtn = strtr($delFormTpl, $delVars);
        }

        $showChecked = '';
        if ($def['show_badge']) {
            $showChecked = ' checked';
        }

        $rowVars = [
            '{{CSRF_TOKEN}}'    => $csrfEsc,
            '{{RANK_VALUE}}'    => (string)$rv,
            '{{ZONE_LABEL}}'    => system_role_zone_label($rv),
            '{{BADGE_CLASS}}'   => system_esc(core_get_rank_badge_class($rv)),
            '{{LABEL}}'         => $labelEsc,
            '{{FEE}}'           => (string)(int)$def['fee'],
            '{{CURRENCY_UNIT}}' => system_esc($currencyUnit),
            '{{SHOW_CHECKED}}'  => $showChecked,
            '{{BG_COLOR}}'      => system_esc((string)$def['bg_color']),
            '{{TEXT_COLOR}}'    => system_esc((string)$def['text_color']),
            '{{DELETE_CELL}}'   => $delBtn,
        ];
        $html .= strtr($rowTpl, $rowVars);
    }

    return $html;
}
