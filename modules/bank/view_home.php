<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bank/receipt.php';

#[\NoDiscard]
function bank_load_tpl(string $relPath): string
{
    $fullPath = TEMPLATES_DIR . $relPath;
    $content = false;
    if (is_file($fullPath)) {
        $content = file_get_contents($fullPath);
    }
    if ($content === false) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    return $content;
}

#[\NoDiscard]
function bank_extract_block(string $tpl, string $blockName): string
{
    $startTag = '<!-- ================= [BLOCK: ' . $blockName . '] ここからコピー ================= -->';
    $endTag = '<!-- ================= [BLOCK: ' . $blockName . '] ここまでコピー ================= -->';
    $startPos = strpos($tpl, $startTag);
    if ($startPos === false) {
        return '';
    }
    $contentStart = $startPos + strlen($startTag);
    $endPos = strpos($tpl, $endTag, $contentStart);
    if ($endPos === false) {
        return '';
    }
    return trim(substr($tpl, $contentStart, $endPos - $contentStart));
}

#[\NoDiscard]
function bank_get_base_path(): string
{
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    if ($scriptDir === '' || $scriptDir === '/') {
        return '';
    }
    return $scriptDir;
}

#[\NoDiscard]
function bank_build_rank_badge(int $roleRank): string
{
    if (!core_should_show_rank_badge($roleRank)) {
        return '';
    }
    return '<span class="' . bank_esc(core_get_rank_badge_class($roleRank)) . '">' . bank_esc(core_get_rank_label($roleRank)) . '</span>';
}

#[\NoDiscard]
function bank_build_mode_tabs(string $activeTab): string
{
    $base = bank_esc(bank_get_base_path());
    $icons = [
        'home'     => '<svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><rect x="7" y="7" width="10" height="10" rx="1"/></svg>',
        'receive'  => '<svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>',
        'passbook' => '<svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>',
    ];
    $tabs = [
        'home'     => ['url' => $base . '/home',     'label' => '支払う'],
        'receive'  => ['url' => $base . '/receive',  'label' => '受取QR'],
        'passbook' => ['url' => $base . '/passbook', 'label' => '通帳'],
    ];

    $html = '<nav class="tabs" aria-label="画面切り替え">';
    foreach ($tabs as $key => $tab) {
        $tabClass = 'tab';
        $ariaAttr = '';
        if ($activeTab === $key) {
            $tabClass = 'tab tab-active';
            $ariaAttr = ' aria-current="page"';
        }
        $html .= '<a href="' . $tab['url'] . '" class="' . $tabClass . '"' . $ariaAttr . '>' . $icons[$key] . ' <span>' . $tab['label'] . '</span></a>';
    }
    return $html . '</nav>';
}

#[\NoDiscard]
function bank_fetch_account_summary(PDO $pdo, int $accountId): array
{
    $stmt = $pdo->prepare('SELECT nickname, role_rank FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $acc = $stmt->fetch(PDO::FETCH_ASSOC);

    $nicknameRaw = (string)($_SESSION['nickname'] ?? '');
    $roleRank = (int)($_SESSION['role_rank'] ?? 0);
    if ($acc !== false) {
        $nicknameRaw = (string)$acc['nickname'];
        $roleRank = (int)$acc['role_rank'];
    }
    $nickname = bank_esc($nicknameRaw);

    $stmtBal = $pdo->prepare("SELECT COALESCE(SUM(credit_amount), 0) - COALESCE(SUM(debit_amount), 0) FROM ledger_entries WHERE account_id = :id AND subject_code = '2010'");
    $stmtBal->execute([':id' => $accountId]);

    return [
        'nickname' => $nickname,
        'roleRank' => $roleRank,
        'balance'  => number_format((int)$stmtBal->fetchColumn()),
    ];
}

function bank_render_home_screen(PDO $pdo, array $env, int $accountId, string $error, string $notice): void
{
    $info = bank_fetch_account_summary($pdo, $accountId);
    $nickname = $info['nickname'];
    $roleRank = $info['roleRank'];
    $basePath = bank_esc(bank_get_base_path());
    $unit = bank_esc(core_get_currency_unit($env));
    $homeTpl = bank_load_tpl('/bank/home.html');

    $fee = core_get_transfer_fee_yen($roleRank);
    $feeText = '手数料無料';
    if ($fee > 0) {
        $feeText = '送金手数料：' . number_format($fee) . ' ' . $unit;
    }

    $presetTo = '';
    if (isset($_GET['to']) && is_string($_GET['to']) && preg_match('/^[1-9][0-9]{0,17}$/', trim($_GET['to']))) {
        $presetTo = trim($_GET['to']);
    }

    $errHtml = '';
    if ($error !== '') {
        $errHtml = '<div class="error">' . bank_esc($error) . '</div>';
    }

    $notHtml = '';
    if ($notice !== '') {
        $notHtml = '<div class="notice">' . bank_esc($notice) . '</div>';
    }

    $honorific = ' 様';
    if (core_is_staff($roleRank)) {
        $honorific = '';
    }

    $summary = strtr(bank_extract_block($homeTpl, 'SUMMARY'), [
        '{{BASE_PATH}}'     => $basePath,
        '{{ERROR_BLOCK}}'   => $errHtml,
        '{{NOTICE_BLOCK}}'  => $notHtml,
        '{{NICKNAME}}'      => $nickname,
        '{{HONORIFIC}}'     => $honorific,
        '{{ACCOUNT_NO}}'    => (string)$accountId,
        '{{BALANCE}}'       => $info['balance'],
        '{{CURRENCY_UNIT}}' => $unit,
        '{{RANK_BADGE}}'    => bank_build_rank_badge($roleRank),
    ]);

    $tipRaw = strtolower(trim((string)($env['ENABLE_TIP'] ?? 'true')));
    $tipEnabled = !in_array($tipRaw, ['false', '0', 'off', 'no'], true);
    $tipHintSuffix = '';
    $tipCardHtml = '';
    if ($tipEnabled) {
        $tipHintSuffix = '（チップ追加OK）';
        $tipCardHtml = strtr(bank_extract_block($homeTpl, 'TIP_CARD'), ['{{CURRENCY_UNIT}}' => $unit]);
    }

    $transfer = strtr(bank_extract_block($homeTpl, 'TRANSFER_FORM'), [
        '{{BASE_PATH}}'       => $basePath,
        '{{CSRF_TOKEN}}'      => bank_esc((string)($_SESSION['bank_csrf'] ?? '')),
        '{{FEE_INFO}}'        => bank_esc($feeText),
        '{{PRESET_TO}}'       => bank_esc($presetTo),
        '{{TIP_HINT_SUFFIX}}' => $tipHintSuffix,
        '{{TIP_CARD}}'        => $tipCardHtml,
        '{{CURRENCY_UNIT}}'   => $unit,
    ]);

    $body = bank_build_mode_tabs('home')
        . bank_pop_receipt_html($pdo, $accountId, $nickname, $roleRank, $unit)
        . $summary
        . $transfer;

    $extraJs = [
        'assets/core/jsQR.js',
        'assets/bank/qr_scan.js',
        'assets/bank/lookup.js',
    ];
    core_render_layout($env, '支払う', bank_build_nav($roleRank), $body, [], $extraJs);
}
