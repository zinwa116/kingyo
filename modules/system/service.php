<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function system_handle_post(PDO $pdo, string $action, string $maintLockFile, string $eventLockFile): array
{
    if ($action === 'emergency_stop') {
        if (file_put_contents($maintLockFile, date('c'), LOCK_EX) === false) {
            return ['error' => 'ロックファイル（maintenance.lock）の作成に失敗しました。storage権限を確認してください。', 'notice' => ''];
        }
        api_set_emergency_stop($pdo, true);
        return ['error' => '', 'notice' => '緊急メンテナンスモードを有効化しました。一般利用および全APIを即時遮断しています。'];
    }
    if ($action === 'emergency_resume') {
        if (is_file($maintLockFile) && !unlink($maintLockFile)) {
            return ['error' => 'ロックファイル（maintenance.lock）の削除に失敗しました。storage権限を確認してください。', 'notice' => ''];
        }
        api_set_emergency_stop($pdo, false);
        return ['error' => '', 'notice' => '緊急メンテナンスモードを解除し、システム全体の稼働を再開しました。'];
    }
    if ($action === 'event_open') {
        if (file_put_contents($eventLockFile, date('c'), LOCK_EX) === false) {
            return ['error' => 'ロックファイル（event_open.lock）の作成に失敗しました。storage権限を確認してください。', 'notice' => ''];
        }
        return ['error' => '', 'notice' => 'ログイン制限を解除しました。共用Wi-Fiや端末使い回しでの連続失敗ロックを無効にしています。'];
    }
    if ($action === 'event_close') {
        if (is_file($eventLockFile) && !unlink($eventLockFile)) {
            return ['error' => 'ロックファイル（event_open.lock）の削除に失敗しました。storage権限を確認してください。', 'notice' => ''];
        }
        return ['error' => '', 'notice' => 'ログイン制限解除を終了し、通常のセキュリティ制限に戻しました。'];
    }
    return ['error' => '不正な操作リクエストです。', 'notice' => ''];
}

