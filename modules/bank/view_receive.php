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
    if ($rawBankName === '') {
        $rawBankName = 'Kingyo';
    }
    $bankName = bank_esc($rawBankName);

    $tipRaw = strtolower(trim((string)($env['ENABLE_TIP'] ?? 'true')));
    $tipEnabled = !in_array($tipRaw, ['false', '0', 'off', 'no'], true);
    $tipGuideSuffix = '';
    if ($tipEnabled) {
        $tipGuideSuffix = '（チップの上乗せは可能です）';
    }

    $honorific = ' 様';
    if (core_is_staff($roleRank)) {
        $honorific = '';
    }

    $csrfToken = '';
    if (isset($_SESSION['bank_csrf']) && is_string($_SESSION['bank_csrf'])) {
        $csrfToken = $_SESSION['bank_csrf'];
    }

    $receiveVars = [
        '{{BANK_NAME}}'        => $bankName,
        '{{NICKNAME}}'         => $nickname,
        '{{HONORIFIC}}'        => $honorific,
        '{{ACCOUNT_NO}}'       => (string)$accountId,
        '{{CURRENCY_UNIT}}'    => bank_esc(core_get_currency_unit($env)),
        '{{TIP_GUIDE_SUFFIX}}' => $tipGuideSuffix,
        '{{RANK_BADGE}}'       => bank_build_rank_badge($roleRank),
        '{{CSRF_TOKEN}}'       => bank_esc($csrfToken),
    ];
    $receiveHtml = strtr(bank_load_tpl('/bank/receive_qr.html'), $receiveVars);

    $body = bank_build_mode_tabs('receive') . $receiveHtml;

    $extraCss = [
        'assets/bank/receive_qr.css',
    ];

    $extraJs = [
        'assets/bank/qr_my.js',
    ];

    core_render_layout($env, '受取QR', bank_build_nav($roleRank), $body, $extraCss, $extraJs);
}
