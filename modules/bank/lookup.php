<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function bank_handle_recipient_lookup(PDO $pdo, array $env, int $myAccountId): void
{
    $method = '';
    $rawId = '';
    $targetId = 0;
    $now = 0;
    $history = [];
    $recent = [];
    $i = 0;
    $ts = 0;
    $sql = '';
    $stmt = null;
    $selfRow = false;
    $row = false;
    $bankCode = '';
    $bankName = '';
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');

    $method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : '';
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

    $rawId = is_string($_GET['id'] ?? null) ? trim($_GET['id']) : '';
    if ($rawId === '' || preg_match('/^[1-9][0-9]{0,17}$/', $rawId) !== 1) {
        echo json_encode(['ok' => false, 'error' => ''], $flags);
        return;
    }

    $targetId = (int)$rawId;
    if ($targetId === $myAccountId) {
        echo json_encode(['ok' => false, 'error' => '自分自身の口座は指定できません。'], $flags);
        return;
    }

    $now = time();
    $history = isset($_SESSION['lookup_timestamps']) && is_array($_SESSION['lookup_timestamps']) ? $_SESSION['lookup_timestamps'] : [];
    for ($i = 0; $i < count($history); $i++) {
        $ts = (int)$history[$i];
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

    $sql = 'SELECT status, must_change_password FROM accounts WHERE id = :id LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $myAccountId]);
    $selfRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($selfRow === false || $selfRow['status'] !== 'active' || (int)$selfRow['must_change_password'] !== 0) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '現在この操作は利用できません。'], $flags);
        return;
    }

    $sql = 'SELECT id, nickname, status FROM accounts WHERE id = :id LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $targetId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false || $row['status'] !== 'active') {
        echo json_encode(['ok' => false, 'error' => '該当する有効な口座が見つかりません。'], $flags);
        return;
    }

    $bankCode = isset($env['BANK_CODE']) && is_string($env['BANK_CODE']) ? $env['BANK_CODE'] : '0001';
    $bankName = isset($env['BANK_NAME']) && is_string($env['BANK_NAME']) ? $env['BANK_NAME'] : 'System Bank';

    echo json_encode([
        'ok' => true,
        'bank_code' => $bankCode,
        'bank_name' => $bankName,
        'account_id' => (int)$row['id'],
        'nickname' => (string)$row['nickname'],
    ], $flags);
}
