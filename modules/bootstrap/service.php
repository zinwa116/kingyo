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
    return trim(is_string($cleaned) ? $cleaned : '');
}

#[\NoDiscard]
function bootstrap_validate_president_input(string $nickname, string $loginId, string $password, string $passwordConfirm, bool $isTestMode = false): array
{
    $errors = [];
    $cleanNick = bootstrap_clean_nickname($nickname);
    $nickLen = mb_strlen($cleanNick, 'UTF-8');
    $normId = strtolower(trim($loginId));
    $minIdLen = $isTestMode ? 4 : 8;
    $minPassLen = $isTestMode ? 6 : 12;

    if ($cleanNick === '' || $nickLen < 1 || $nickLen > 50) {
        $errors[] = 'ニックネームは1〜50文字で入力してください。';
    }
    if (preg_match('/^[a-z0-9_-]{' . $minIdLen . ',32}$/', $normId) !== 1) {
        $errors[] = 'ログインIDは' . $minIdLen . '〜32文字の半角英数字・アンダースコア・ハイフンのみ指定できます。';
    }
    if (strlen($password) < $minPassLen || strlen($password) > 128) {
        $errors[] = '頭取パスワードは' . $minPassLen . '〜128文字で設定してください。';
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
    $env = [];
    $bankCode = '0001';
    $now = '';
    $businessDate = '';
    $prevHash = str_repeat('0', 64);
    $accountId = 0;
    $payloadJson = '';
    $auditRecordHash = '';
    $lockDir = dirname($lockFilePath);

    if (is_file($lockFilePath) || count(bootstrap_validate_president_input($cleanNick, $normId, $password, $password, true)) > 0 || bootstrap_create_tables($pdo) !== true) {
        throw new RuntimeException('Invalid bootstrap state or input.');
    }
    $env = core_load_env(ROOT_DIR . '/.env');
    $bankCode = isset($env['BANK_CODE']) && is_string($env['BANK_CODE']) && $env['BANK_CODE'] !== '' ? $env['BANK_CODE'] : '0001';
    $nowStmt = $pdo->query("SELECT DATE_FORMAT(NOW(6), '%Y-%m-%d %H:%i:%s.%f'), DATE_FORMAT(NOW(6), '%Y-%m-%d')");
    $nowRow = $nowStmt !== false ? $nowStmt->fetch(PDO::FETCH_NUM) : false;
    $now = is_array($nowRow) ? (string)$nowRow[0] : date('Y-m-d H:i:s') . '.000000';
    $businessDate = is_array($nowRow) ? (string)$nowRow[1] : date('Y-m-d');

    $pdo->beginTransaction();
    try {
        bootstrap_seed_master_and_zero_account($pdo, $now);
        $sql = 'INSERT INTO accounts (login_id, nickname, role_rank, auth_hash, must_change_password, status, created_at, updated_at) VALUES (:login_id, :nickname, 1000, :hash, 0, :status, :created, :updated)';
        $pdo->prepare($sql)->execute([':login_id' => $normId, ':nickname' => $cleanNick, ':hash' => password_hash($password, PASSWORD_DEFAULT), ':status' => 'active', ':created' => $now, ':updated' => $now]);
        $accountId = (int)$pdo->lastInsertId();

        bootstrap_seed_initial_issuance($pdo, $accountId, $bankCode, $businessDate, $now);
        $sql = 'INSERT INTO system_ledger_limits (total_limit_yen, approved_by_account_id, prev_hash, record_hash, created_at) VALUES (1000000, :by, :prev, :rec, :created)';
        $pdo->prepare($sql)->execute([':by' => $accountId, ':prev' => $prevHash, ':rec' => hash('sha256', $prevHash . '|1000000|' . $accountId . '|' . $now), ':created' => $now]);

        $payloadJson = json_encode(['account_id' => $accountId, 'nickname' => $cleanNick, 'initial_limit_yen' => 1000000], JSON_THROW_ON_ERROR);
        $auditRecordHash = hash('sha256', $prevHash . '|BOOTSTRAP_INIT|' . $payloadJson . '|' . $now);
        $sql = 'INSERT INTO audit_logs (actor_account_id, action_type, payload_json, prev_hash, record_hash, created_at) VALUES (:actor, :act, :pay, :prev, :rec, :created)';
        $pdo->prepare($sql)->execute([':actor' => $accountId, ':act' => 'BOOTSTRAP_INIT', ':pay' => $payloadJson, ':prev' => $prevHash, ':rec' => $auditRecordHash, ':created' => $now]);

        if ((!is_dir($lockDir) && !mkdir($lockDir, 0750, true) && !is_dir($lockDir)) || file_put_contents($lockFilePath, json_encode(['locked_at' => $now, 'genesis_hash' => $auditRecordHash], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX) === false) {
            throw new RuntimeException('Failed to write bootstrap lock file.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['account_id' => $accountId, 'nickname' => $cleanNick, 'genesis_hash' => $auditRecordHash];
}

