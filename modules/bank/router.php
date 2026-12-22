<?php

declare(strict_types=1);

if (!defined('MODULES_DIR') || !isset($page)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/env.php';
require_once MODULES_DIR . '/core/db.php';
require_once MODULES_DIR . '/core/ranks.php';
require_once MODULES_DIR . '/bank/schema.php';
require_once MODULES_DIR . '/bank/transfer.php';
require_once MODULES_DIR . '/bank/account_update.php';
require_once MODULES_DIR . '/bank/lookup.php';
require_once MODULES_DIR . '/bank/qr_sign.php';
require_once MODULES_DIR . '/bank/view.php';

$settings = core_load_settings(false);
$currencyUnit = core_get_currency_unit($settings);
$minPasswordLen = max(1, min(72, (int)($settings['MIN_PASSWORD_LEN'] ?? 6)));
$pdo = core_connect_db($settings);
bank_ensure_schema($pdo);

$scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$basePath = $scriptDir;
if ($scriptDir === '' || $scriptDir === '/') {
    $basePath = '';
}
$accountId = (int)($_SESSION['account_id'] ?? 0);

$stmtAcc = $pdo->prepare('SELECT role_rank, status, must_change_password FROM accounts WHERE id = :id LIMIT 1');
$stmtAcc->execute([':id' => $accountId]);
$accRow = false;
if ($accountId > 0) {
    $accRow = $stmtAcc->fetch(PDO::FETCH_ASSOC);
}

if ($accRow === false || ($accRow['status'] ?? '') !== 'active') {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . $basePath . '/login');
    exit;
}

$_SESSION['role_rank'] = (int)$accRow['role_rank'];
$_SESSION['must_change_password'] = (int)$accRow['must_change_password'];
$mustChangePw = ((int)$accRow['must_change_password'] === 1);

if ($mustChangePw && $page !== 'password') {
    if ($page === 'lookup_recipient' || $page === 'qr_sign') {
        http_response_code(403);
        exit;
    }
    header('Location: ' . $basePath . '/password');
    exit;
}

if ($page === 'lookup_recipient') {
    bank_handle_recipient_lookup($pdo, $settings, $accountId);
    exit;
}

if ($page === 'qr_sign') {
    bank_handle_qr_sign($settings, $accountId);
    exit;
}

if (!isset($_SESSION['bank_csrf']) || !is_string($_SESSION['bank_csrf'])) {
    $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$notice = '';
if ($mustChangePw) {
    $notice = '仮パスワードでログイン中です。新しいパスワードを設定してください。';
}
if (isset($_SESSION['bank_flash_notice']) && is_string($_SESSION['bank_flash_notice'])) {
    $notice = $_SESSION['bank_flash_notice'];
    unset($_SESSION['bank_flash_notice']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $postedToken = $_POST['csrf_token'];
    }

    if (!hash_equals($_SESSION['bank_csrf'], $postedToken)) {
        http_response_code(403);
        $error = 'セキュリティトークンが無効です。ページを再読み込みしてください。';
    } elseif ($page === 'home' && ($_POST['action'] ?? '') === 'transfer') {
        if (is_file(STORAGE_DIR . '/maintenance.lock')) {
            $error = '現在緊急メンテナンス中のため、送金処理は停止しています。';
        } else {
            $toAccId = (int)($_POST['to_account_id'] ?? 0);
            $amtVal = (int)($_POST['amount'] ?? 0);
            $qrPayloadRaw = '';
            if (isset($_POST['qr_payload']) && is_string($_POST['qr_payload'])) {
                $qrPayloadRaw = $_POST['qr_payload'];
            }

            $qrCheck = bank_verify_and_enforce_qr_transfer(
                $settings,
                $qrPayloadRaw,
                $toAccId,
                $amtVal,
                (string)($_POST['item_name'] ?? ''),
                (string)($_POST['support_message'] ?? ''),
                (string)($_POST['memo'] ?? '')
            );

            if ($qrCheck['error'] !== '') {
                $error = $qrCheck['error'];
            } else {
                $idemKey = bin2hex(random_bytes(24));
                $error = bank_execute_transfer($pdo, $accountId, $toAccId, $amtVal, $qrCheck['memo'], 'WEB', $idemKey);

                if ($error === '') {
                    $stmtTx = $pdo->prepare('SELECT g.id, a.nickname FROM tx_groups g LEFT JOIN accounts a ON a.id = :to_id WHERE g.idempotency_key = :idem LIMIT 1');
                    $stmtTx->execute([':to_id' => $toAccId, ':idem' => $idemKey]);
                    $txInfo = $stmtTx->fetch(PDO::FETCH_ASSOC);
                    $_SESSION['last_receipt_tx_id'] = (int)($txInfo['id'] ?? 0);
                    $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));

                    $cpNick = trim((string)($txInfo['nickname'] ?? ''));
                    $cpDisp = '口座番号：' . $toAccId;
                    if ($cpNick !== '') {
                        $cpDisp = $cpNick . '（口座番号：' . $toAccId . '）';
                    }

                    $_SESSION['bank_flash_notice'] = $cpDisp . ' へ ' . number_format($amtVal) . ' ' . $currencyUnit . 'のお支払いが完了しました（完了時刻：' . date('H:i:s') . '）。';
                    header('Location: ' . $basePath . '/home');
                    exit;
                }
            }
        }
    } elseif ($page === 'nickname') {
        $error = bank_update_nickname($pdo, $accountId, (string)($_POST['nickname'] ?? ''));
        if ($error === '') {
            $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['bank_flash_notice'] = 'ニックネームを変更しました。';
            header('Location: ' . $basePath . '/nickname');
            exit;
        }
    } elseif ($page === 'password') {
        $next = (string)($_POST['new_password'] ?? '');
        $confirm = $next;
        if (isset($_POST['new_password_confirm'])) {
            $confirm = (string)$_POST['new_password_confirm'];
        }
        $error = bank_update_password($pdo, $accountId, (string)($_POST['current_password'] ?? ''), $next, $confirm, $minPasswordLen);
        if ($error === '') {
            $_SESSION['bank_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['must_change_password'] = 0;
            $_SESSION['bank_flash_notice'] = 'パスワードを変更しました。';
            header('Location: ' . $basePath . '/password');
            exit;
        }
    }
}

$pageNum = 1;
if (isset($_GET['pg'])) {
    $pageNum = max(1, (int)$_GET['pg']);
}
bank_render_page($pdo, $settings, $accountId, $page, $pageNum, $error, $notice);
