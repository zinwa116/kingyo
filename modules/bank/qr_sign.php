<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function bank_get_qr_signing_secret(array $settings): string
{
    $existing = '';
    if (isset($settings['QR_SIGNING_SECRET']) && is_string($settings['QR_SIGNING_SECRET'])) {
        $existing = trim($settings['QR_SIGNING_SECRET']);
    }
    if (strlen($existing) >= 64) {
        return $existing;
    }

    $generated = bin2hex(random_bytes(32));
    core_save_settings(['QR_SIGNING_SECRET' => $generated]);
    return $generated;
}

#[\NoDiscard]
function bank_compute_qr_signature(string $secret, string $bankCode, string $toAcc, int $amt, string $memo, int $fix): string
{
    $canonical = json_encode([
        'v'    => 1,
        'bank' => $bankCode,
        'to'   => $toAcc,
        'amt'  => $amt,
        'memo' => $memo,
        'fix'  => $fix,
    ], JSON_UNESCAPED_UNICODE);

    if ($canonical === false) {
        throw new RuntimeException('Failed to encode QR canonical payload.');
    }
    return hash_hmac('sha256', $canonical, $secret);
}

#[\NoDiscard]
function bank_sanitize_qr_memo(string $raw, int $maxLen): string
{
    $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', '', $raw);
    if (!is_string($cleaned)) {
        $cleaned = '';
    }
    return mb_substr(trim($cleaned), 0, $maxLen, 'UTF-8');
}

function bank_handle_qr_sign(array $settings, int $myAccountId): void
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');

    $method = '';
    if (is_string($_SERVER['REQUEST_METHOD'] ?? null)) {
        $method = $_SERVER['REQUEST_METHOD'];
    }
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method Not Allowed'], $flags);
        return;
    }

    if ($myAccountId <= 0 || session_status() !== PHP_SESSION_ACTIVE) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'ログインが必要です。'], $flags);
        return;
    }

    $postedToken = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $postedToken = $_POST['csrf_token'];
    }
    $sessToken = '';
    if (isset($_SESSION['bank_csrf']) && is_string($_SESSION['bank_csrf'])) {
        $sessToken = $_SESSION['bank_csrf'];
    }
    if ($sessToken === '' || !hash_equals($sessToken, $postedToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'セキュリティトークンが無効です。ページを再読み込みしてください。'], $flags);
        return;
    }

    $rawAmt = '';
    if (isset($_POST['amt']) && is_string($_POST['amt'])) {
        $rawAmt = trim($_POST['amt']);
    }

    $amt = 0;
    if ($rawAmt !== '' && $rawAmt !== '0') {
        if (preg_match('/^[1-9][0-9]{0,12}$/', $rawAmt) !== 1) {
            echo json_encode(['ok' => false, 'error' => '金額は1以上の整数で指定してください。'], $flags);
            return;
        }
        $amt = (int)$rawAmt;
        if ($amt < 1 || $amt > 1000000000000) {
            echo json_encode(['ok' => false, 'error' => '金額が許容範囲外です。'], $flags);
            return;
        }
    }

    $rawMemo = '';
    if (isset($_POST['memo']) && is_string($_POST['memo'])) {
        $rawMemo = $_POST['memo'];
    }
    $memo = bank_sanitize_qr_memo($rawMemo, 50);

    $toAcc = (string)$myAccountId;
    if ($amt === 0 && $memo === '') {
        echo json_encode(['ok' => true, 'qr_text' => $toAcc], $flags);
        return;
    }

    $fix = 0;
    if ($amt > 0) {
        $fix = 1;
    }

    $bankCode = core_get_bank_code($settings);
    $secret = bank_get_qr_signing_secret($settings);
    $sig = bank_compute_qr_signature($secret, $bankCode, $toAcc, $amt, $memo, $fix);

    $payload = [
        'v'    => 1,
        'to'   => $toAcc,
        'amt'  => $amt,
        'memo' => $memo,
        'fix'  => $fix,
        'sig'  => $sig,
    ];
    $qrText = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($qrText === false) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'QRデータの生成に失敗しました。'], $flags);
        return;
    }

    echo json_encode(['ok' => true, 'qr_text' => $qrText], $flags);
}

#[\NoDiscard]
function bank_verify_and_enforce_qr_transfer(
    array $settings,
    string $rawQrPayload,
    int $postedToAccId,
    int $postedAmt,
    string $postedItemName,
    string $postedSupportMsg,
    string $postedLegacyMemo
): array {
    $trimmed = trim($rawQrPayload);
    if ($trimmed === '') {
        $combined = bank_build_combined_memo($postedItemName, $postedSupportMsg, $postedLegacyMemo);
        return ['error' => '', 'memo' => $combined];
    }

    if (!str_starts_with($trimmed, '{')) {
        if (preg_match('/^[1-9][0-9]{0,17}$/', $trimmed) !== 1) {
            return ['error' => 'QRコードデータが不正です。再度読み取ってください。', 'memo' => ''];
        }
        if ((int)$trimmed !== $postedToAccId) {
            return ['error' => 'QRコードの振込先口座番号が一致しません。', 'memo' => ''];
        }
        $combined = bank_build_combined_memo($postedItemName, $postedSupportMsg, $postedLegacyMemo);
        return ['error' => '', 'memo' => $combined];
    }

    $decoded = json_decode($trimmed, true);
    if (!is_array($decoded)) {
        return ['error' => 'QRコードのJSON形式が不正です。再度読み取ってください。', 'memo' => ''];
    }

    $ver = $decoded['v'] ?? null;
    $toStr = '';
    if (isset($decoded['to']) && (is_string($decoded['to']) || is_int($decoded['to']))) {
        $toStr = trim((string)$decoded['to']);
    }
    $amtRaw = $decoded['amt'] ?? null;
    $memoRaw = $decoded['memo'] ?? null;
    $fixRaw = $decoded['fix'] ?? null;
    $sigRaw = $decoded['sig'] ?? null;

    if ($ver !== 1 || preg_match('/^[1-9][0-9]{0,17}$/', $toStr) !== 1) {
        return ['error' => '未対応または不正なQRコードです。', 'memo' => ''];
    }
    if (!is_int($amtRaw) || $amtRaw < 0 || $amtRaw > 1000000000000) {
        return ['error' => 'QRコードの金額データが不正です。', 'memo' => ''];
    }
    if (!is_string($memoRaw) || !is_int($fixRaw) || ($fixRaw !== 0 && $fixRaw !== 1)) {
        return ['error' => 'QRコードのデータ構造が不正です。', 'memo' => ''];
    }
    if (!is_string($sigRaw) || preg_match('/^[0-9a-f]{64}$/', $sigRaw) !== 1) {
        return ['error' => '署名のない、または改ざんされたQRコードは使用できません。', 'memo' => ''];
    }

    $bankCode = core_get_bank_code($settings);
    $secret = bank_get_qr_signing_secret($settings);
    $expectedSig = bank_compute_qr_signature($secret, $bankCode, $toStr, $amtRaw, $memoRaw, $fixRaw);

    if (!hash_equals($expectedSig, $sigRaw)) {
        return ['error' => 'QRコードの電子署名検証に失敗しました（改ざん検知）。', 'memo' => ''];
    }

    if ((int)$toStr !== $postedToAccId) {
        return ['error' => 'QRコードで指定された振込先口座番号は変更できません。', 'memo' => ''];
    }

    if ($fixRaw === 1 && $amtRaw > 0 && $postedAmt < $amtRaw) {
        $unit = core_get_currency_unit($settings);
        return [
            'error' => '定価（' . number_format($amtRaw) . ' ' . $unit . '）未満の金額ではお支払いできません。',
            'memo'  => '',
        ];
    }

    $lockedItem = bank_sanitize_qr_memo($memoRaw, 60);
    if ($lockedItem !== '') {
        $combined = bank_build_combined_memo($lockedItem, $postedSupportMsg, '');
        return ['error' => '', 'memo' => $combined];
    }

    $combined = bank_build_combined_memo($postedItemName, $postedSupportMsg, $postedLegacyMemo);
    return ['error' => '', 'memo' => $combined];
}

#[\NoDiscard]
function bank_build_combined_memo(string $itemName, string $supportMsg, string $legacyMemo): string
{
    $itemClean = trim($itemName);
    $msgClean = trim($supportMsg);
    $legacyClean = trim($legacyMemo);

    $combined = '';
    if ($itemClean !== '' && $msgClean !== '') {
        $combined = $itemClean . ' / ' . $msgClean;
    } elseif ($itemClean !== '') {
        $combined = $itemClean;
    } elseif ($msgClean !== '') {
        $combined = $msgClean;
    } else {
        $combined = $legacyClean;
    }
    return mb_substr($combined, 0, 100, 'UTF-8');
}
