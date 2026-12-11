<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function bank_update_nickname(PDO $pdo, int $accountId, string $nickname): string
{
    $trimmed = '';
    $sql = 'UPDATE accounts SET nickname = :nickname, updated_at = NOW(6) WHERE id = :id';

    $trimmed = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $nickname));
    if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 50) {
        return 'ニックネームは1文字以上50文字以内で入力してください。';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':nickname' => $trimmed,
        ':id' => $accountId,
    ]);

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['nickname'] = $trimmed;
    }
    return '';
}

#[\NoDiscard]
function bank_update_password(PDO $pdo, int $accountId, string $currentPassword, string $newPassword, string $confirmPassword = '', bool $isTest = false): string
{
    $isRelaxed = false;
    $minLen = 12;
    $hash = '';
    $newHash = '';
    $sqlSel = 'SELECT auth_hash FROM accounts WHERE id = :id LIMIT 1';
    $sqlUpd = 'UPDATE accounts SET auth_hash = :hash, must_change_password = 0, updated_at = NOW(6) WHERE id = :id';

    if ($currentPassword === '' || $newPassword === '') {
        return '現在のパスワードと新しいパスワードを入力してください。';
    }
    if ($confirmPassword !== '' && $newPassword !== $confirmPassword) {
        return '新しいパスワードと確認用パスワードが一致しません。';
    }

    $isRelaxed = $isTest || is_file(STORAGE_DIR . '/event_open.lock');
    $minLen = $isRelaxed ? 6 : 12;
    if (strlen($newPassword) < $minLen) {
        return '新しいパスワードは' . $minLen . '文字以上で入力してください。';
    }

    $stmt = $pdo->prepare($sqlSel);
    $stmt->execute([':id' => $accountId]);
    $hash = (string)$stmt->fetchColumn();

    if ($hash === '' || !password_verify($currentPassword, $hash)) {
        return '現在のパスワードが正しくありません。';
    }

    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $upd = $pdo->prepare($sqlUpd);
    $upd->execute([
        ':hash' => $newHash,
        ':id' => $accountId,
    ]);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    return '';
}
