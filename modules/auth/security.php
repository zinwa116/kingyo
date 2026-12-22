<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function auth_ensure_rate_limit_table(PDO $pdo): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS login_rate_limits (
    ip_hash CHAR(64) PRIMARY KEY COMMENT '接続元IPアドレスのソルト付きSHA-256ハッシュ値',
    fail_count INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '連続ログイン失敗回数（5回以上でロック）',
    locked_until DATETIME(6) NULL COMMENT 'ログインロック解除予定日時（未ロック時はNULL）',
    updated_at DATETIME(6) NOT NULL COMMENT '最終更新日時'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='ログイン試行回数制限・ブルートフォース対策テーブル'
SQL;
    $pdo->exec($sql);
}

#[\NoDiscard]
function auth_get_client_ip_hash(array $env): string
{
    $salt = (string)($env['DB_NAME'] ?? 'system_bank') . '|0000';
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return hash('sha256', $salt . '|' . $ip);
}

#[\NoDiscard]
function auth_is_ip_locked(PDO $pdo, string $ipHash): bool
{
    $sql = 'SELECT 1 FROM login_rate_limits WHERE ip_hash = :ip AND locked_until IS NOT NULL AND locked_until > NOW(6) LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':ip' => $ipHash]);
    return ($stmt->fetchColumn() !== false);
}

function auth_record_login_failure(PDO $pdo, string $ipHash): void
{
    $sql = <<<SQL
INSERT INTO login_rate_limits (ip_hash, fail_count, locked_until, updated_at)
VALUES (:ip, 1, NULL, NOW(6))
ON DUPLICATE KEY UPDATE
    fail_count = IF(locked_until IS NOT NULL AND locked_until <= NOW(6), 1, fail_count + 1),
    locked_until = IF(
        IF(locked_until IS NOT NULL AND locked_until <= NOW(6), 1, fail_count + 1) >= 5,
        COALESCE(IF(locked_until > NOW(6), locked_until, NULL), DATE_ADD(NOW(6), INTERVAL 15 MINUTE)),
        NULL
    ),
    updated_at = NOW(6)
SQL;
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':ip' => $ipHash]);
}

#[\NoDiscard]
function auth_check_and_increment_register_limit(PDO $pdo, string $regIpHash): bool
{
    $sqlSel = 'SELECT fail_count, updated_at FROM login_rate_limits WHERE ip_hash = :ip LIMIT 1 FOR UPDATE';
    $stmt = $pdo->prepare($sqlSel);
    $stmt->execute([':ip' => $regIpHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false) {
        $sqlIns = 'INSERT INTO login_rate_limits (ip_hash, fail_count, locked_until, updated_at) VALUES (:ip, 1, NULL, NOW(6))';
        $pdo->prepare($sqlIns)->execute([':ip' => $regIpHash]);
        return true;
    }

    $chkExpired = $pdo->prepare('SELECT 1 FROM login_rate_limits WHERE ip_hash = :ip AND updated_at <= DATE_SUB(NOW(6), INTERVAL 24 HOUR) LIMIT 1');
    $chkExpired->execute([':ip' => $regIpHash]);
    if ($chkExpired->fetchColumn() !== false) {
        $sqlReset = 'UPDATE login_rate_limits SET fail_count = 1, updated_at = NOW(6) WHERE ip_hash = :ip';
        $pdo->prepare($sqlReset)->execute([':ip' => $regIpHash]);
        return true;
    }

    if ((int)$row['fail_count'] >= 3) {
        return false;
    }

    $sqlUpd = 'UPDATE login_rate_limits SET fail_count = fail_count + 1, updated_at = NOW(6) WHERE ip_hash = :ip';
    $pdo->prepare($sqlUpd)->execute([':ip' => $regIpHash]);
    return true;
}

#[\NoDiscard]
function auth_process_register(
    PDO $pdo,
    string $loginId,
    string $nickname,
    string $password,
    string $passwordConfirm,
    int $minLoginIdLen = 4,
    int $minPasswordLen = 6,
    string $regIpHash = '',
    bool $isEventOpen = false
): string {
    $safeMinId = max(1, min(32, $minLoginIdLen));
    $safeMinPass = max(1, min(72, $minPasswordLen));
    $idPattern = '/^[a-zA-Z0-9_-]{' . $safeMinId . ',32}$/';
    $cleanNick = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $nickname));

    if (preg_match($idPattern, $loginId) !== 1) {
        return 'ログインIDの形式が正しくありません。';
    }
    if (mb_strlen($cleanNick, 'UTF-8') < 1 || mb_strlen($cleanNick, 'UTF-8') > 50) {
        return 'ニックネームは1〜50文字で入力してください。';
    }
    if (strlen($password) < $safeMinPass || strlen($password) > 72 || $password !== $passwordConfirm) {
        return 'パスワードの文字数が基準外か、確認用と一致しません。';
    }

    try {
        $pdo->beginTransaction();

        if (!$isEventOpen && $regIpHash !== '') {
            if (!auth_check_and_increment_register_limit($pdo, $regIpHash)) {
                $pdo->rollBack();
                return '同一端末・ネットワークからの新規口座開設上限（3回）に達しました。窓口へお問い合わせください。';
            }
        }

        $sqlCheck = 'SELECT id FROM accounts WHERE login_id = :login_id LIMIT 1';
        $stmt = $pdo->prepare($sqlCheck);
        $stmt->execute([':login_id' => $loginId]);
        if ($stmt->fetch() !== false) {
            $pdo->rollBack();
            return 'そのログインIDはすでに使用されています。';
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $sqlIns = 'INSERT INTO accounts (login_id, nickname, role_rank, auth_hash, must_change_password, status, created_at, updated_at) VALUES (:id, :nick, 0, :hash, 0, :st, NOW(6), NOW(6))';
        $ins = $pdo->prepare($sqlIns);
        $ins->execute([
            ':id'   => $loginId,
            ':nick' => $cleanNick,
            ':hash' => $hash,
            ':st'   => 'pending',
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return '口座開設申請の処理中にエラーが発生しました。';
    }

    return '';
}

#[\NoDiscard]
function auth_attempt_login(PDO $pdo, string $ipHash, string $loginId, string $password, bool $isEventOpen = false): array
{
    $dummyHash = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    $sqlSel = 'SELECT id, nickname, role_rank, auth_hash, must_change_password, status FROM accounts WHERE login_id = :id LIMIT 1';
    $stmt = $pdo->prepare($sqlSel);
    $stmt->execute([':id' => $loginId]);
    $acc = $stmt->fetch(PDO::FETCH_ASSOC);

    $targetHash = $dummyHash;
    if ($acc !== false && (int)$acc['id'] > 1) {
        $targetHash = (string)$acc['auth_hash'];
    }
    $isValid = password_verify($password, $targetHash);

    if ($acc === false || (int)$acc['id'] <= 1 || !$isValid) {
        if (!$isEventOpen) {
            auth_record_login_failure($pdo, $ipHash);
        }
        return ['ok' => false, 'error' => 'ログインIDまたはパスワードが正しくありません。'];
    }
    if ($acc['status'] === 'pending') {
        return ['ok' => false, 'error' => 'この口座は現在「承認待ち」です。行員の承認後にログインできます。'];
    }
    if ($acc['status'] === 'frozen') {
        return ['ok' => false, 'error' => 'この口座は凍結されています。窓口へお問い合わせください。'];
    }

    $sqlDel = 'DELETE FROM login_rate_limits WHERE ip_hash = :ip';
    $del = $pdo->prepare($sqlDel);
    $del->execute([':ip' => $ipHash]);
    return [
        'ok'                   => true,
        'account_id'           => (int)$acc['id'],
        'nickname'             => $acc['nickname'],
        'role_rank'            => (int)$acc['role_rank'],
        'must_change_password' => (int)$acc['must_change_password'],
    ];
}
