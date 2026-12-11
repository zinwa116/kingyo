<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function core_render_layout(array $env, string $pageTitle, string $navHtml, string $bodyHtml, array $extraCss = []): void
{
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    $basePath = ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;
    $bankName = '';
    $bankSubtitle = '';
    $safeTitle = '';
    $extraLinks = '';
    $cssHref = '';
    $siteHeader = '';
    $homeUrl = $basePath . '/home';
    $logoUrl = $basePath . '/assets/img/logo.svg';

    $bankName = htmlspecialchars(
        isset($env['BANK_NAME']) && is_string($env['BANK_NAME']) && $env['BANK_NAME'] !== '' ? $env['BANK_NAME'] : 'Kingyo',
        ENT_QUOTES,
        'UTF-8'
    );
    $bankSubtitle = htmlspecialchars(
        isset($env['BANK_SUBTITLE']) && is_string($env['BANK_SUBTITLE']) && $env['BANK_SUBTITLE'] !== '' ? $env['BANK_SUBTITLE'] : 'ミニネット銀行システム',
        ENT_QUOTES,
        'UTF-8'
    );
    $safeTitle = htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');

    for ($i = 0; $i < count($extraCss); $i++) {
        $cssHref = (string)$extraCss[$i];
        if ($cssHref !== '' && !str_starts_with($cssHref, '/') && !str_starts_with($cssHref, 'http')) {
            $cssHref = $basePath . '/' . $cssHref;
        }
        $extraLinks .= '    <link rel="stylesheet" href="' . htmlspecialchars($cssHref, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }

    if (trim($navHtml) !== '') {
        $siteHeader = "    <header class=\"site-header\">\n"
            . "        <div class=\"header-inner\">\n"
            . "            <a href=\"" . htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') . "\" class=\"site-logo-link\"><img src=\"" . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . "\" alt=\"" . $bankName . "\" class=\"site-logo\"></a>\n"
            . "            <details class=\"nav-menu\">\n"
            . "                <summary class=\"nav-toggle\">メニュー</summary>\n"
            . "                <nav class=\"nav-dropdown\">" . $navHtml . "</nav>\n"
            . "            </details>\n"
            . "        </div>\n"
            . "        <h1 class=\"page-bar\">" . $safeTitle . "</h1>\n"
            . "    </header>\n";
    }

    $header = strtr((string)file_get_contents(TEMPLATES_DIR . '/common/header.html'), [
        '{{PAGE_TITLE}}' => $safeTitle,
        '{{BANK_NAME}}' => $bankName,
        '{{BANK_SUBTITLE}}' => $bankSubtitle,
        '{{SITE_HEADER}}' => $siteHeader,
        '{{EXTRA_CSS}}' => $extraLinks,
    ]);
    $footer = strtr((string)file_get_contents(TEMPLATES_DIR . '/common/footer.html'), [
        '{{BANK_NAME}}' => $bankName,
    ]);

    header('Content-Type: text/html; charset=UTF-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    echo $header . $bodyHtml . $footer;
}
