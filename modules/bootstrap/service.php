<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bootstrap/seed.php';

#[\NoDiscard]
function bootstrap_clean_nickname(string $nickname): string
{
    $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', '', $nickname);
    if (!is_string($cleaned)) {
        return '';
    }
    return trim($cleaned);
}

#[\NoDiscard]
function bootstrap_validate_president_input(
    string $nickname,
    string $loginId,
    string $password,
    string $passwordConfirm,
    int $minLoginIdLen = 4,
    int $minPasswordLen = 6
): array {
    $errors = [];
    $cleanNick = bootstrap_clean_nickname($nickname);
    $nickLen = mb_strlen($cleanNick, 'UTF-8');
    $normId = strtolower(trim($loginId));
    $safeMinId = max(1, min(32, $minLoginIdLen));
    $safeMinPass = max(1, min(72, $minPasswordLen));

    if ($cleanNick === '' || $nickLen < 1 || $nickLen > 50) {
        $errors[] = 'ニックネームは1〜50文字で入力してください。';
    }
    if (preg_match('/^[a-z0-9_-]{' . $safeMinId . ',32}$/', $normId) !== 1) {
        $errors[] = 'ログインIDは' . $safeMinId . '〜32文字の半角英数字・アンダースコア・ハイフンのみ指定できます。';
    }
    if (strlen($password) < $safeMinPass || strlen($password) > 72) {
        $errors[] = '頭取パスワードは' . $safeMinPass . '〜72文字で設定してください。';
    }
    if ($password !== $passwordConfirm) {
        $errors[] = 'パスワードと確認用パスワードが一致しません。';
    }
    return $errors;
}

#[\NoDiscard]
function bootstrap_execute_setup(PDO $pdo, string $nickname, string $loginId, string $password, string $lockFilePath): array
{
    $cleanNick = bootstrap_clean_nickname($nickname);
    $normId = strtolower(trim($loginId));
    $settings = core_load_settings(false);
    $minLoginIdLen = max(1, min(32, (int)($settings['MIN_LOGIN_ID_LEN'] ?? 4)));
    $minPasswordLen = max(1, min(72, (int)($settings['MIN_PASSWORD_LEN'] ?? 6)));
    $bankCode = '0000';
    $prevHash = str_repeat('0', 64);
    $lockDir = dirname($lockFilePath);

    if (is_file($lockFilePath)) {
        throw new RuntimeException('Bootstrap is already locked.');
    }
    $inputErrors = bootstrap_validate_president_input($cleanNick, $normId, $password, $password, $minLoginIdLen, $minPasswordLen);
    if (count($inputErrors) > 0) {
        throw new RuntimeException('Invalid president input.');
    }
    if (bootstrap_create_tables($pdo) !== true) {
        throw new RuntimeException('Failed to create database tables.');
    }

    $now = date('Y-m-d H:i:s') . '.000000';
    $businessDate = date('Y-m-d');
    $nowStmt = $pdo->query("SELECT DATE_FORMAT(NOW(6), '%Y-%m-%d %H:%i:%s.%f'), DATE_FORMAT(NOW(6), '%Y-%m-%d')");
    if ($nowStmt !== false) {
        $nowRow = $nowStmt->fetch(PDO::FETCH_NUM);
        if (is_array($nowRow)) {
            $now = (string)$nowRow[0];
            $businessDate = (string)$nowRow[1];
        }
    }

    $pdo->beginTransaction();
    try {
        bootstrap_seed_master_and_system_accounts($pdo, $now);

        $sqlAcc = 'INSERT INTO accounts (login_id, nickname, role_rank, auth_hash, must_change_password, status, created_at, updated_at) VALUES (:login_id, :nickname, 1000, :hash, 0, :status, :created, :updated)';
        $pdo->prepare($sqlAcc)->execute([
            ':login_id' => $normId,
            ':nickname' => $cleanNick,
            ':hash'     => password_hash($password, PASSWORD_DEFAULT),
            ':status'   => 'active',
            ':created'  => $now,
            ':updated'  => $now,
        ]);
        $accountId = (int)$pdo->lastInsertId();
        if ($accountId !== 2) {
            throw new RuntimeException('President account ID must be 2.');
        }

        bootstrap_seed_initial_issuance($pdo, 1, $bankCode, $businessDate, $now);

        $sqlLim = 'INSERT INTO system_ledger_limits (total_limit_yen, approved_by_account_id, prev_hash, record_hash, created_at) VALUES (1000000, :by, :prev, :rec, :created)';
        $pdo->prepare($sqlLim)->execute([
            ':by'      => $accountId,
            ':prev'    => $prevHash,
            ':rec'     => hash('sha256', $prevHash . '|1000000|' . $accountId . '|' . $now),
            ':created' => $now,
        ]);

        $payloadJson = json_encode(['account_id' => $accountId, 'vault_id' => 1, 'nickname' => $cleanNick, 'initial_limit_yen' => 1000000], JSON_THROW_ON_ERROR);
        $auditRecordHash = hash('sha256', $prevHash . '|BOOTSTRAP_INIT|' . $payloadJson . '|' . $now);
        $sqlAud = 'INSERT INTO audit_logs (actor_account_id, action_type, payload_json, prev_hash, record_hash, created_at) VALUES (:actor, :act, :pay, :prev, :rec, :created)';
        $pdo->prepare($sqlAud)->execute([
            ':actor'   => $accountId,
            ':act'     => 'BOOTSTRAP_INIT',
            ':pay'     => $payloadJson,
            ':prev'    => $prevHash,
            ':rec'     => $auditRecordHash,
            ':created' => $now,
        ]);

        if (!is_dir($lockDir) && !mkdir($lockDir, 0750, true) && !is_dir($lockDir)) {
            throw new RuntimeException('Failed to create lock directory.');
        }
        $lockPayload = json_encode(['locked_at' => $now, 'genesis_hash' => $auditRecordHash], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($lockFilePath, $lockPayload, LOCK_EX) === false) {
            throw new RuntimeException('Failed to write bootstrap lock file.');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'account_id'   => $accountId,
        'nickname'     => $cleanNick,
        'genesis_hash' => $auditRecordHash,
    ];
}
