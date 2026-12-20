<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function bank_handle_recipient_lookup(PDO $pdo, array $settings, int $myAccountId): void
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');

    $method = '';
    if (is_string($_SERVER['REQUEST_METHOD'] ?? null)) {
        $method = $_SERVER['REQUEST_METHOD'];
    }
    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method Not Allowed'], $flags);
        return;
    }

    if ($myAccountId <= 0 || session_status() !== PHP_SESSION_ACTIVE) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'ログインが必要です。'], $flags);
        return;
    }

    $rawId = '';
    if (is_string($_GET['id'] ?? null)) {
        $rawId = trim($_GET['id']);
    }
    if ($rawId === '' || preg_match('/^[1-9][0-9]{0,17}$/', $rawId) !== 1) {
        echo json_encode(['ok' => false, 'error' => ''], $flags);
        return;
    }

    $targetId = (int)$rawId;
    $isAdminCtx = (($_GET['context'] ?? '') === 'admin') && ((int)($_SESSION['role_rank'] ?? 0) >= 300);
    if ($targetId === $myAccountId && !$isAdminCtx) {
        echo json_encode(['ok' => false, 'error' => '自分自身の口座は指定できません。'], $flags);
        return;
    }

    $now = time();
    $history = [];
    if (isset($_SESSION['lookup_timestamps']) && is_array($_SESSION['lookup_timestamps'])) {
        $history = $_SESSION['lookup_timestamps'];
    }
    $recent = [];
    foreach ($history as $item) {
        $ts = (int)$item;
        if (($now - $ts) < 60) {
            $recent[] = $ts;
        }
    }

    if (count($recent) >= 15) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => '照会回数の上限に達しました。少し時間をおいてください。'], $flags);
        return;
    }

    $recent[] = $now;
    $_SESSION['lookup_timestamps'] = $recent;

    $stmt = $pdo->prepare('SELECT status, must_change_password FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $myAccountId]);
    $selfRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($selfRow === false || $selfRow['status'] !== 'active' || (int)$selfRow['must_change_password'] !== 0) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '現在この操作は利用できません。'], $flags);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, nickname, role_rank, status FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $targetId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false || $row['status'] !== 'active') {
        echo json_encode(['ok' => false, 'error' => '該当する有効な口座が見つかりません。'], $flags);
        return;
    }

    $bankCode = '0000';
    if (isset($settings['BANK_CODE']) && is_string($settings['BANK_CODE'])) {
        $bankCode = $settings['BANK_CODE'];
    }
    $bankName = 'System Bank';
    if (isset($settings['BANK_NAME']) && is_string($settings['BANK_NAME'])) {
        $bankName = $settings['BANK_NAME'];
    }

    $targetRank = (int)$row['role_rank'];
    $honorific = ' 様';
    if (core_is_staff($targetRank)) {
        $honorific = '';
    }

    echo json_encode([
        'ok'         => true,
        'bank_code'  => $bankCode,
        'bank_name'  => $bankName,
        'account_id' => (int)$row['id'],
        'nickname'   => (string)$row['nickname'],
        'honorific'  => $honorific,
    ], $flags);
}
