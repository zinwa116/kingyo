<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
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
function system_build_rank_rows_html(string $csrfEsc, string $currencyUnit): string
{
    $rowTpl = (string)file_get_contents(TEMPLATES_DIR . '/system/rank_row.html');
    $protected = system_rank_protected_keys();
    $html = '';

    foreach (core_get_rank_definitions(true) as $rankKey => $def) {
        $rv = (int)$rankKey;
        $labelEsc = htmlspecialchars((string)$def['label'], ENT_QUOTES, 'UTF-8');

        if (in_array($rv, $protected, true)) {
            $delBtn = '<span class="text-muted text-sm">基本枠</span>';
        } else {
            $delBtn = '<form method="post" class="inline-form" data-confirm="肩書「' . $labelEsc . '（' . $rv . '）」を削除しますか？">'
                . '<input type="hidden" name="csrf_token" value="' . $csrfEsc . '">'
                . '<input type="hidden" name="action" value="rank_delete">'
                . '<input type="hidden" name="rank_value" value="' . $rv . '">'
                . '<button type="submit" class="btn-danger btn-sm">削除</button>'
                . '</form>';
        }

        $showChecked = '';
        if ($def['show_badge']) {
            $showChecked = ' checked';
        }

        $rowVars = [
            '{{CSRF_TOKEN}}'    => $csrfEsc,
            '{{RANK_VALUE}}'    => (string)$rv,
            '{{ZONE_LABEL}}'    => system_role_zone_label($rv),
            '{{BADGE_CLASS}}'   => htmlspecialchars(core_get_rank_badge_class($rv), ENT_QUOTES, 'UTF-8'),
            '{{LABEL}}'         => $labelEsc,
            '{{FEE}}'           => (string)(int)$def['fee'],
            '{{CURRENCY_UNIT}}' => htmlspecialchars($currencyUnit, ENT_QUOTES, 'UTF-8'),
            '{{SHOW_CHECKED}}'  => $showChecked,
            '{{BG_COLOR}}'      => htmlspecialchars((string)$def['bg_color'], ENT_QUOTES, 'UTF-8'),
            '{{TEXT_COLOR}}'    => htmlspecialchars((string)$def['text_color'], ENT_QUOTES, 'UTF-8'),
            '{{DELETE_CELL}}'   => $delBtn,
        ];
        $html .= strtr($rowTpl, $rowVars);
    }

    return $html;
}
