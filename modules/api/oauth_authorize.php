<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/nav.php';
require_once MODULES_DIR . '/core/view.php';

#[\NoDiscard]
function api_oauth_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

#[\NoDiscard]
function api_oauth_base_path(): string
{
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    if ($scriptDir === '' || $scriptDir === '/') {
        return '';
    }
    return $scriptDir;
}

function api_handle_oauth_authorize_code(PDO $pdo, array $env, float $startNs): void
{
    $accId = (int)($_SESSION['account_id'] ?? 0);
    $method = '';
    if (is_string($_SERVER['REQUEST_METHOD'] ?? null)) {
        $method = $_SERVER['REQUEST_METHOD'];
    }

    $keyPrefix = '';
    if ($method === 'POST' && is_string($_POST['client_prefix'] ?? null)) {
        $keyPrefix = trim($_POST['client_prefix']);
    } elseif (is_string($_GET['client_prefix'] ?? null)) {
        $keyPrefix = trim($_GET['client_prefix']);
    }

    if ($accId <= 0 || preg_match('/^[a-zA-Z0-9_.-]{1,32}$/', $keyPrefix) !== 1) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 400, ['ok' => false, 'error' => 'Invalid request or session.']);
        return;
    }

    $stmt = $pdo->prepare('SELECT nickname, role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accId]);
    $acc = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($acc === false || $acc['status'] !== 'active' || (int)$acc['must_change_password'] !== 0) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 403, ['ok' => false, 'error' => 'Account is not eligible.']);
        return;
    }

    $stmtKey = $pdo->prepare("SELECT id, service_name, merchant_account_id FROM api_keys WHERE key_prefix = :pref AND status = 'active' LIMIT 1");
    $stmtKey->execute([':pref' => $keyPrefix]);
    $keyRow = $stmtKey->fetch(PDO::FETCH_ASSOC);
    if ($keyRow === false) {
        api_respond_logged($pdo, 'oauth_authorize', $startNs, 404, ['ok' => false, 'error' => 'Client application not found.']);
        return;
    }

    if (!isset($_SESSION['oauth_csrf']) || !is_string($_SESSION['oauth_csrf'])) {
        $_SESSION['oauth_csrf'] = bin2hex(random_bytes(32));
    }

    $roleRank = (int)$acc['role_rank'];
    $basePath = api_oauth_base_path();
    $serviceName = api_oauth_esc((string)$keyRow['service_name']);
    $nickname = api_oauth_esc((string)$acc['nickname']);
    $csrf = api_oauth_esc($_SESSION['oauth_csrf']);
    $prefixEsc = api_oauth_esc($keyPrefix);
    $baseEsc = api_oauth_esc($basePath);

    if ($method === 'POST') {
        $postedToken = '';
        if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
            $postedToken = $_POST['csrf_token'];
        }
        if (!hash_equals($_SESSION['oauth_csrf'], $postedToken)) {
            api_respond_logged($pdo, 'oauth_authorize', $startNs, 403, ['ok' => false, 'error' => 'Invalid CSRF token.']);
            return;
        }

        $decision = (string)($_POST['decision'] ?? '');
        if ($decision !== 'approve') {
            $_SESSION['oauth_csrf'] = bin2hex(random_bytes(32));
            header('Location: ' . $basePath . '/home');
            exit;
        }

        $_SESSION['oauth_csrf'] = bin2hex(random_bytes(32));
        $code = bin2hex(random_bytes(24));
        $stmtIns = $pdo->prepare('INSERT INTO oauth_auth_codes (code_hash, api_key_id, account_id, expires_at, created_at) VALUES (:ch, :kid, :aid, DATE_ADD(NOW(6), INTERVAL 5 MINUTE), NOW(6))');
        $stmtIns->execute([
            ':ch'  => hash('sha256', $code),
            ':kid' => (int)$keyRow['id'],
            ':aid' => $accId,
        ]);

        api_record_perf_log($pdo, 'oauth_authorize', 200, $startNs);
        $codeEsc = api_oauth_esc($code);
        $issuedBody = <<<HTML
<div class="card">
    <h2>外部アプリ連携を許可しました</h2>
    <p>連携先サービス：<strong>{$serviceName}</strong></p>
    <div class="card bg-gray">
        <p class="text-sub">ワンタイム認可コード（有効期限：5分）</p>
        <p class="text-bold mb-0">{$codeEsc}</p>
    </div>
    <p class="text-sub">※このコードを連携先のアプリ・端末に入力してください。</p>
    <a href="{$baseEsc}/home" class="btn-sub">ホームへ戻る</a>
</div>
HTML;
        core_render_layout($env, '外部連携の完了', core_build_nav($roleRank), $issuedBody, []);
        return;
    }

    api_record_perf_log($pdo, 'oauth_authorize', 200, $startNs);
    $confirmBody = <<<HTML
<div class="card">
    <h2>外部サービス連携の確認</h2>
    <p>以下の外部サービスが、あなたの口座との連携およびお支払い権限を求めています。</p>
    <div class="card bg-gray">
        <p>連携先サービス：<strong>{$serviceName}</strong></p>
        <p class="mb-0">対象口座：<strong>{$nickname}</strong>（口座番号：{$accId}）</p>
    </div>
    <p class="text-sub">※信頼できるお店・サービスの場合のみ「許可する」を押してください。</p>
    <form method="post" action="{$baseEsc}/oauth/authorize">
        <input type="hidden" name="csrf_token" value="{$csrf}">
        <input type="hidden" name="client_prefix" value="{$prefixEsc}">
        <button type="submit" name="decision" value="approve">連携を許可する</button>
        <button type="submit" name="decision" value="deny" class="btn-sub mb-0">キャンセル</button>
    </form>
</div>
HTML;
    core_render_layout($env, '外部連携の確認', core_build_nav($roleRank), $confirmBody, []);
}
