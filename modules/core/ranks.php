<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/rank_store.php';

#[\NoDiscard]
function core_get_rank_definitions(bool $refresh = false): array
{
    return core_load_ranks_from_store($refresh);
}

#[\NoDiscard]
function core_get_rank_label(int $rank): string
{
    $defs = core_get_rank_definitions();
    if (isset($defs[$rank])) {
        return $defs[$rank]['label'];
    }
    return '不明(' . $rank . ')';
}

#[\NoDiscard]
function core_should_show_rank_badge(int $rank): bool
{
    $defs = core_get_rank_definitions();
    if (isset($defs[$rank])) {
        return (bool)$defs[$rank]['show_badge'];
    }
    return false;
}

#[\NoDiscard]
function core_get_rank_badge_class(int $rank): string
{
    $defs = core_get_rank_definitions();
    if (isset($defs[$rank])) {
        if ($rank < 0) {
            return 'badge badge-rank-m' . abs($rank);
        }
        return 'badge badge-rank-' . $rank;
    }
    return 'badge';
}

#[\NoDiscard]
function core_build_dynamic_badge_css(): string
{
    $css = '';
    foreach (core_get_rank_definitions() as $rank => $def) {
        $rv = (int)$rank;
        if ($rv < 0) {
            $suffix = 'm' . abs($rv);
        } else {
            $suffix = (string)$rv;
        }

        $bg = '#0f766e';
        if (preg_match('/^#[0-9a-fA-F]{6}$/', (string)$def['bg_color']) === 1) {
            $bg = (string)$def['bg_color'];
        }

        $fg = '#ffffff';
        if (preg_match('/^#[0-9a-fA-F]{6}$/', (string)$def['text_color']) === 1) {
            $fg = (string)$def['text_color'];
        }

        $css .= '.badge-rank-' . $suffix . '{background-color:' . $bg . ';color:' . $fg . ';border-color:' . $bg . ';}';
    }

    if ($css !== '') {
        return "    <style>\n        " . $css . "\n    </style>\n";
    }
    return '';
}

#[\NoDiscard]
function core_get_transfer_fee_yen(int $rank): int
{
    $defs = core_get_rank_definitions();
    if (isset($defs[$rank])) {
        return (int)$defs[$rank]['fee'];
    }
    return 0;
}

#[\NoDiscard]
function core_is_staff(int $rank): bool
{
    return $rank >= 200;
}

#[\NoDiscard]
function core_can_access_office(int $rank): bool
{
    return $rank >= 100;
}

#[\NoDiscard]
function core_can_view_ledger(int $rank): bool
{
    return $rank === 100 || $rank >= 300;
}

#[\NoDiscard]
function core_is_president(int $rank): bool
{
    return $rank >= 1000;
}
