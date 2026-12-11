<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/admin/ledger_ops.php';

#[\NoDiscard]
function admin_handle_post(PDO $pdo, array $post, int $myRank, int $actorId): array
{
    $action = (string)($post['action'] ?? '');
    $mode = '';
    $amt = 0;
    $bDate = '';
    $parts = [];
    $err = '';
    $targetId = 0;
    $target = false;
    $newStatus = '';
    $newRank = 0;
    $defs = [];
    $tempPass = '';

    if ($action === 'supply') {
        if (!core_is_president($myRank)) {
            return ['error' => '通貨供給量の変更は頭取のみ実行できます。', 'notice' => ''];
        }
        $mode = (string)($post['mode'] ?? 'add');
        $amt = (int)($post['amount'] ?? 0);
        $err = admin_execute_supply($pdo, $mode, $amt);
        return ['error' => $err, 'notice' => ($err === '') ? '通貨供給量を変更しました。' : ''];
    }
    if ($action === 'daily_close') {
        if (!core_can_view_ledger($myRank) || $myRank < 300) {
            return ['error' => '日次締めを実行する権限がありません。', 'notice' => ''];
        }
        $bDate = trim((string)($post['business_date'] ?? ''));
        $parts = explode('-', $bDate);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bDate) !== 1 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
            return ['error' => '対象勘定日は有効な日付（YYYY-MM-DD）で指定してください。', 'notice' => ''];
        }
        $err = admin_execute_daily_closing($pdo, $bDate, $actorId);
        return ['error' => $err, 'notice' => ($err === '') ? ('勘定日 ' . $bDate . ' の日次締め・検算ハッシュを確定しました。') : ''];
    }

    $targetId = (int)($post['target_id'] ?? 0);
    if ($targetId <= 1 || $targetId === $actorId) {
        return ['error' => '対象口座が不正、または操作権限がありません。', 'notice' => ''];
    }

    $sqlTarget = 'SELECT id, role_rank FROM accounts WHERE id = :id LIMIT 1';
    $tStmt = $pdo->prepare($sqlTarget);
    $tStmt->execute([':id' => $targetId]);
    $target = $tStmt->fetch(PDO::FETCH_ASSOC);
    if ($target === false || (int)$target['role_rank'] >= $myRank) {
        return ['error' => '自分と同等以上の階級の口座は操作できません。', 'notice' => ''];
    }

    if ($action === 'status') {
        $newStatus = (string)($post['new_status'] ?? '');
        if (!in_array($newStatus, ['active', 'frozen'], true)) {
            return ['error' => '指定された口座状態が不正です。', 'notice' => ''];
        }
        $sqlStatus = 'UPDATE accounts SET status = :st, updated_at = NOW(6) WHERE id = :id';
        $upd = $pdo->prepare($sqlStatus);
        $upd->execute([':st' => $newStatus, ':id' => $targetId]);
        return ['error' => '', 'notice' => '口座番号 ' . $targetId . ' の状態を更新しました。'];
    }
    if ($action === 'role_rank') {
        $newRank = (int)($post['new_rank'] ?? 0);
        $defs = core_get_rank_definitions();
        if (!isset($defs[$newRank]) || $newRank >= $myRank) {
            return ['error' => '指定された役職・ランクは付与できません。', 'notice' => ''];
        }
        $sqlRank = 'UPDATE accounts SET role_rank = :rk, updated_at = NOW(6) WHERE id = :id';
        $upd = $pdo->prepare($sqlRank);
        $upd->execute([':rk' => $newRank, ':id' => $targetId]);
        return ['error' => '', 'notice' => '口座番号 ' . $targetId . ' を「' . core_get_rank_label($newRank) . '」へ変更しました。'];
    }
    if ($action === 'temp_password') {
        if ($myRank < 200) {
            return ['error' => '仮パスワードを発行する権限がありません。', 'notice' => ''];
        }
        $tempPass = bin2hex(random_bytes(4));
        $sqlPw = 'UPDATE accounts SET auth_hash = :hash, must_change_password = 1, updated_at = NOW(6) WHERE id = :id';
        $upd = $pdo->prepare($sqlPw);
        $upd->execute([':hash' => password_hash($tempPass, PASSWORD_DEFAULT), ':id' => $targetId]);
        return ['error' => '', 'notice' => '口座番号 ' . $targetId . ' の仮パスワードを発行しました：【 ' . $tempPass . ' 】（次回ログイン時に変更必須）'];
    }

    return ['error' => '不正な操作リクエストです。', 'notice' => ''];
}
