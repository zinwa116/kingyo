<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/nav.php';
require_once MODULES_DIR . '/core/view.php';
require_once MODULES_DIR . '/bank/view_home.php';
require_once MODULES_DIR . '/bank/view_receive.php';
require_once MODULES_DIR . '/bank/view_passbook.php';

#[\NoDiscard]
function bank_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

#[\NoDiscard]
function bank_build_nav(int $roleRank): string
{
    return core_build_nav($roleRank);
}

function bank_render_page(PDO $pdo, array $env, int $accountId, string $page, int $pageNum, string $error, string $notice): void
{
    if ($page === 'nickname' || $page === 'password') {
        bank_render_sub_settings($pdo, $env, $accountId, $page, $error, $notice);
        return;
    }
    if ($page === 'receive') {
        bank_render_receive_screen($pdo, $env, $accountId);
        return;
    }
    if ($page === 'passbook') {
        bank_render_passbook_screen($pdo, $env, $accountId, $pageNum);
        return;
    }
    bank_render_home_screen($pdo, $env, $accountId, $error, $notice);
}

function bank_render_sub_settings(PDO $pdo, array $env, int $accountId, string $page, string $error, string $notice): void
{
    $sql = 'SELECT nickname, role_rank, must_change_password FROM accounts WHERE id = :id LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $accountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row !== false) {
        $nickname = bank_esc((string)$row['nickname']);
        $roleRank = (int)$row['role_rank'];
        $mustChangePw = (int)$row['must_change_password'];
    } else {
        $nickname = bank_esc((string)($_SESSION['nickname'] ?? ''));
        $roleRank = (int)($_SESSION['role_rank'] ?? 0);
        $mustChangePw = 0;
    }

    $csrf = bank_esc((string)($_SESSION['bank_csrf'] ?? ''));
    $pwMinLen = (string)max(1, min(72, (int)($env['MIN_PASSWORD_LEN'] ?? 6)));

    $title = 'パスワード変更';
    $tplFile = '/bank/password_form.html';
    if ($page === 'nickname') {
        $title = 'ニックネーム変更';
        $tplFile = '/bank/nickname_form.html';
    }

    $tplPath = TEMPLATES_DIR . $tplFile;
    $rawTpl = false;
    if (is_file($tplPath)) {
        $rawTpl = file_get_contents($tplPath);
    }
    if ($rawTpl === false) {
        throw new RuntimeException('Template not found: ' . $tplFile);
    }

    $errHtml = '';
    if ($error !== '') {
        $errHtml = '<div class="error">' . bank_esc($error) . '</div>';
    }

    $notHtml = '';
    if ($notice !== '') {
        $notHtml = '<div class="notice">' . bank_esc($notice) . '</div>';
    }

    $navHtml = '';
    if ($mustChangePw !== 1) {
        $navHtml = bank_build_nav($roleRank);
    }

    $basePath = bank_esc(bank_get_base_path());

    $body = strtr($rawTpl, [
        '{{BASE_PATH}}'    => $basePath,
        '{{ERROR_BLOCK}}'  => $errHtml,
        '{{NOTICE_BLOCK}}' => $notHtml,
        '{{NICKNAME}}'     => $nickname,
        '{{CSRF_TOKEN}}'   => $csrf,
        '{{PW_MIN_LEN}}'   => $pwMinLen,
    ]);
    core_render_layout($env, $title, $navHtml, $body, []);
}
