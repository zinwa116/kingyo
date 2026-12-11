<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function bootstrap_handle_db_step(array $post): string
{
    $host = trim((string)($post['db_host'] ?? ''));
    $port = (int)($post['db_port'] ?? 3306);
    $name = trim((string)($post['db_name'] ?? ''));
    $user = trim((string)($post['db_user'] ?? ''));
    $pass = (string)($post['db_pass'] ?? '');

    if ($host === '' || preg_match('/^[a-zA-Z0-9._-]+$/', $host) !== 1) {
        return 'ホスト名を正しく入力してください。';
    }
    if ($port < 1 || $port > 65535) {
        return 'ポート番号は1〜65535で入力してください。';
    }
    if ($name === '' || preg_match('/^[a-zA-Z0-9_-]+$/', $name) !== 1) {
        return 'データベース名を正しく入力してください。';
    }
    if ($user === '' || preg_match('/^[a-zA-Z0-9._-]+$/', $user) !== 1) {
        return 'データベースユーザー名を正しく入力してください。';
    }

    $cfg = [
        'DB_HOST' => $host,
        'DB_PORT' => (string)$port,
        'DB_NAME' => $name,
        'DB_USER' => $user,
        'DB_PASS' => $pass,
        'DB_CHARSET' => 'utf8mb4',
    ];
    try {
        (void)core_open_mysql_pdo($cfg);
    } catch (Throwable $e) {
        return 'データベースに接続できませんでした。ホスト名・データベース名・ユーザー名・パスワードを確認してください。';
    }

    core_save_settings($cfg);
    return '';
}
