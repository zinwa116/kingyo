<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function core_get_rank_definitions(): array
{
    return [
        -30 => ['label' => 'スパム', 'group' => 'restricted', 'fee' => 0],
        -20 => ['label' => '誤登録', 'group' => 'restricted', 'fee' => 0],
        -10 => ['label' => '保留', 'group' => 'restricted', 'fee' => 0],
        0 => ['label' => 'お客', 'group' => 'customer', 'fee' => 100],
        10 => ['label' => 'ブロンズ', 'group' => 'customer', 'fee' => 50],
        20 => ['label' => 'シルバー', 'group' => 'customer', 'fee' => 0],
        30 => ['label' => 'ゴールド', 'group' => 'customer', 'fee' => 0],
        40 => ['label' => 'プラチナ', 'group' => 'customer', 'fee' => 0],
        50 => ['label' => 'VIP', 'group' => 'customer', 'fee' => 0],
        100 => ['label' => 'インターン', 'group' => 'staff', 'fee' => 0],
        200 => ['label' => '行員', 'group' => 'staff', 'fee' => 0],
        300 => ['label' => '主任', 'group' => 'staff', 'fee' => 0],
        400 => ['label' => '役員', 'group' => 'staff', 'fee' => 0],
        1000 => ['label' => '頭取', 'group' => 'executive', 'fee' => 0],
    ];
}

#[\NoDiscard]
function core_get_rank_label(int $rank): string
{
    $defs = [];
    $defs = core_get_rank_definitions();
    if (isset($defs[$rank])) {
        return $defs[$rank]['label'];
    }
    return '不明(' . $rank . ')';
}

#[\NoDiscard]
function core_get_rank_badge_class(int $rank): string
{
    $defs = [];
    $group = '';
    $defs = core_get_rank_definitions();
    $group = isset($defs[$rank]) ? $defs[$rank]['group'] : ($rank < 0 ? 'restricted' : 'customer');
    return 'badge-' . $group . ' badge-r' . $rank;
}

#[\NoDiscard]
function core_get_transfer_fee_yen(int $rank): int
{
    $defs = [];
    $defs = core_get_rank_definitions();
    if (isset($defs[$rank])) {
        return $defs[$rank]['fee'];
    }
    return 100;
}

#[\NoDiscard]
function core_is_staff(int $rank): bool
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
