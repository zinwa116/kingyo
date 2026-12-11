<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function bank_render_receive_screen(PDO $pdo, array $env, int $accountId): void
{
    $info = bank_fetch_account_summary($pdo, $accountId);
    $nickname = $info['nickname'];
    $roleRank = $info['roleRank'];

    $rawBankName = trim((string)($env['BANK_NAME'] ?? ''));
    $bankName = bank_esc($rawBankName !== '' ? $rawBankName : 'Kingyo');

    $badgeHtml = bank_build_rank_badge($roleRank);
    $rankBadgeBlock = '';
    if ($badgeHtml !== '') {
        $rankBadgeBlock = '<div class="receive-rank-wrap">' . $badgeHtml . '</div>';
    }

    $tipRaw = strtolower(trim((string)($env['ENABLE_TIP'] ?? 'true')));
    $tipEnabled = !in_array($tipRaw, ['false', '0', 'off', 'no'], true);
    $tipGuideSuffix = $tipEnabled ? '（チップの上乗せは可能です）' : '';

    $receiveVars = [
        '{{BANK_NAME}}'        => $bankName,
        '{{NICKNAME}}'         => $nickname,
        '{{HONORIFIC}}'        => core_is_staff($roleRank) ? '' : ' 様',
        '{{ACCOUNT_NO}}'       => (string)$accountId,
        '{{CURRENCY_UNIT}}'    => bank_esc(core_get_currency_unit($env)),
        '{{TIP_GUIDE_SUFFIX}}' => $tipGuideSuffix,
        '{{RANK_BADGE}}'       => $rankBadgeBlock,
    ];
    $receiveHtml = strtr(bank_load_tpl('/bank/receive_qr.html'), $receiveVars);

    $body = bank_build_mode_tabs('receive') . $receiveHtml;

    $extraCss = [
        'assets/bank/bank.css?v=1',
        'assets/bank/badges.css?v=1',
        'assets/bank/forms.css?v=1',
        'assets/bank/qr_print.css?v=1',
        'assets/bank/qr_print_sheet.css?v=1',
    ];
    $extraJs = [
        'assets/bank/qr_my.js?v=1',
    ];

    core_render_layout($env, '受取QR', bank_build_nav($roleRank), $body, $extraCss, $extraJs);
}
