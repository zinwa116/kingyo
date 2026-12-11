<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function core_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function core_resolve_asset_url(string $basePath, string $assetPath): string
{
    if ($assetPath === '') {
        return '';
    }
    if (str_starts_with($assetPath, '/') || str_starts_with($assetPath, 'http')) {
        return $assetPath;
    }
    return $basePath . '/' . $assetPath;
}

function core_get_env_text(array $env, string $key, string $default): string
{
    if (isset($env[$key]) && is_string($env[$key]) && trim($env[$key]) !== '') {
        return trim($env[$key]);
    }
    return $default;
}

function core_render_layout(array $env, string $pageTitle, string $navHtml, string $bodyHtml, array $extraCss = [], array $extraJs = []): void
{
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    $basePath = ($scriptDir === '' || $scriptDir === '/') ? '' : $scriptDir;
    $safeBasePath = core_esc($basePath);
    $safeTitle = core_esc($pageTitle);
    $bankName = core_esc(core_get_env_text($env, 'BANK_NAME', 'Kingyo'));
    $bankSubtitle = core_esc(core_get_env_text($env, 'BANK_SUBTITLE', 'ミニネット銀行システム'));
    $currencyUnit = core_esc(core_get_env_text($env, 'CURRENCY_UNIT', '円'));

    $extraLinks = '';
    foreach ($extraCss as $cssPath) {
        $href = core_resolve_asset_url($basePath, (string)$cssPath);
        if ($href !== '') {
            $extraLinks .= '    <link rel="stylesheet" href="' . core_esc($href) . '">' . "\n";
        }
    }
    if (function_exists('core_build_dynamic_badge_css')) {
        $extraLinks .= core_build_dynamic_badge_css();
    }

    $extraScripts = '';
    foreach ($extraJs as $jsPath) {
        $src = core_resolve_asset_url($basePath, (string)$jsPath);
        if ($src !== '') {
            $isVendor = str_ends_with($src, 'qrcode.min.js') || str_ends_with($src, 'jsQR.js');
            $typeAttr = $isVendor ? '' : ' type="module"';
            $extraScripts .= '    <script' . $typeAttr . ' src="' . core_esc($src) . '"></script>' . "\n";
        }
    }

    $siteHeader = '';
    if (trim($navHtml) !== '') {
        $siteHeader = "    <header class=\"site-header\">\n"
            . "        <div class=\"header-inner\">\n"
            . "            <a href=\"" . core_esc($basePath . '/home') . "\" class=\"site-logo-link\"><img src=\"" . core_esc($basePath . '/assets/img/logo.svg') . "\" alt=\"" . $bankName . "\" class=\"site-logo\"></a>\n"
            . "            <details class=\"nav-menu\">\n"
            . "                <summary class=\"nav-toggle\">メニュー</summary>\n"
            . "                <nav class=\"nav-dropdown\">" . $navHtml . "</nav>\n"
            . "            </details>\n"
            . "        </div>\n"
            . "        <h1 class=\"page-bar\">" . $safeTitle . "</h1>\n"
            . "    </header>\n";
    }

    $header = strtr((string)file_get_contents(TEMPLATES_DIR . '/common/header.html'), [
        '{{BASE_PATH}}' => $safeBasePath,
        '{{PAGE_TITLE}}' => $safeTitle,
        '{{BANK_NAME}}' => $bankName,
        '{{BANK_SUBTITLE}}' => $bankSubtitle,
        '{{CURRENCY_UNIT}}' => $currencyUnit,
        '{{SITE_HEADER}}' => $siteHeader,
        '{{EXTRA_CSS}}' => $extraLinks,
    ]);
    $footer = strtr((string)file_get_contents(TEMPLATES_DIR . '/common/footer.html'), [
        '{{BASE_PATH}}' => $safeBasePath,
        '{{BANK_NAME}}' => $bankName,
        '{{EXTRA_JS}}' => $extraScripts,
    ]);

    header('Content-Type: text/html; charset=UTF-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    echo $header . $bodyHtml . $footer;
}
