<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/admin/ledger_ops.php';
require_once MODULES_DIR . '/admin/view_office_helper.php';

#[\NoDiscard]
function admin_handle_post(PDO $pdo, array $env, array $post, int $myRank, int $actorId): array
{
    $action = (string)($post['action'] ?? '');
    $isMaintenance = is_file(STORAGE_DIR . '/maintenance.lock');

    if ($action === 'supply') {
        if ($isMaintenance) {
            return ['error' => '現在緊急メンテナンス中のため、通貨発行・回収操作は停止しています。', 'notice' => ''];
        }
        if (!core_is_president($myRank)) {
            return ['error' => '通貨供給量の変更は頭取のみ実行できます。', 'notice' => ''];
        }
        $mode = (string)($post['mode'] ?? 'add');
        $amt = (int)($post['amount'] ?? 0);
        $err = admin_execute_supply($pdo, $mode, $amt);
        if ($err !== '') {
            return ['error' => $err, 'notice' => ''];
        }
        return ['error' => '', 'notice' => '通貨供給量を変更しました。'];
    }

    if ($action === 'disburse') {
        if ($isMaintenance) {
            return ['error' => '現在緊急メンテナンス中のため、窓口配布・支給は停止しています。', 'notice' => ''];
        }
        if ($myRank < 300) {
            return ['error' => '窓口配布・支給は主任（ランク300）以上のみ実行できます。', 'notice' => ''];
        }
        $toId = (int)($post['to_account_id'] ?? 0);
        $amt = (int)($post['amount'] ?? 0);
        $rawMemo = (string)($post['memo'] ?? '');
        $qrPayloadRaw = '';
        if (isset($post['qr_payload']) && is_string($post['qr_payload'])) {
            $qrPayloadRaw = $post['qr_payload'];
        }

        $qrCheck = bank_verify_and_enforce_qr_transfer(
            $env,
            $qrPayloadRaw,
            $toId,
            $amt,
            $rawMemo,
            '',
            $rawMemo
        );
        if ($qrCheck['error'] !== '') {
            return ['error' => $qrCheck['error'], 'notice' => ''];
        }

        $unit = core_get_currency_unit($env);
        $err = admin_execute_disburse($pdo, $toId, $amt, $qrCheck['memo'], $actorId);
        if ($err !== '') {
            return ['error' => $err, 'notice' => ''];
        }

        $toStmt = $pdo->prepare('SELECT nickname, role_rank FROM accounts WHERE id = :id LIMIT 1');
        $toStmt->execute([':id' => $toId]);
        $toAcc = $toStmt->fetch(PDO::FETCH_ASSOC);
        $toDisplay = '口座番号 ' . $toId;
        if ($toAcc !== false) {
            $toNick = (string)($toAcc['nickname'] ?? '');
            $toRank = (int)($toAcc['role_rank'] ?? 0);
            $toHonorific = ' 様';
            if (core_is_staff($toRank)) {
                $toHonorific = '';
            }
            $toDisplay = '口座番号 ' . $toId . '（' . $toNick . $toHonorific . '）';
        }

        return ['error' => '', 'notice' => $toDisplay . ' へ ' . number_format($amt) . ' ' . $unit . ' を金庫から配布しました。'];
    }

    if ($action === 'daily_close') {
        if (!core_is_president($myRank)) {
            return ['error' => '日次締めは頭取のみ実行できます。', 'notice' => ''];
        }
        $bDate = trim((string)($post['business_date'] ?? ''));
        $parts = explode('-', $bDate);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bDate) !== 1 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
            return ['error' => '対象勘定日は有効な日付（YYYY-MM-DD）で指定してください。', 'notice' => ''];
        }
        $err = admin_execute_daily_closing($pdo, $bDate, $actorId);
        if ($err !== '') {
            return ['error' => $err, 'notice' => ''];
        }
        return ['error' => '', 'notice' => '勘定日 ' . $bDate . ' の日次締め・検算ハッシュを確定しました。'];
    }

    $targetId = (int)($post['target_id'] ?? 0);
    if ($targetId <= 1 || $targetId === $actorId) {
        return ['error' => '対象口座が不正、または操作権限がありません。', 'notice' => ''];
    }

    $sqlTarget = 'SELECT id, nickname, role_rank, status FROM accounts WHERE id = :id LIMIT 1';
    $tStmt = $pdo->prepare($sqlTarget);
    $tStmt->execute([':id' => $targetId]);
    $target = $tStmt->fetch(PDO::FETCH_ASSOC);
    $targetRank = 0;
    if ($target !== false) {
        $targetRank = (int)$target['role_rank'];
    }
    if ($target === false || $targetRank >= $myRank) {
        return ['error' => '自分と同等以上の階級の口座は操作できません。', 'notice' => ''];
    }

    $targetNick = (string)($target['nickname'] ?? '');
    $honorific = ' 様';
    if (core_is_staff($targetRank)) {
        $honorific = '';
    }
    $targetDisplay = '口座番号 ' . $targetId . '（' . $targetNick . $honorific . '）';

    if ($action === 'status') {
        $newStatus = (string)($post['new_status'] ?? '');
        if (!in_array($newStatus, ['active', 'frozen'], true)) {
            return ['error' => '指定された口座状態が不正です。', 'notice' => ''];
        }
        if ($myRank < 200 && ((string)$target['status'] !== 'pending' || $newStatus !== 'active')) {
            return ['error' => 'インターン権限では新規口座の承認のみ実行できます。', 'notice' => ''];
        }
        $upd = $pdo->prepare('UPDATE accounts SET status = :st, updated_at = NOW(6) WHERE id = :id');
        $upd->execute([':st' => $newStatus, ':id' => $targetId]);
        $msg = $targetDisplay . ' の状態を更新しました。';
        if ($myRank < 200) {
            $msg = $targetDisplay . ' の新規口座を承認しました。';
        }
        return ['error' => '', 'notice' => $msg];
    }

    if ($action === 'role_rank') {
        if ($myRank < 200) {
            return ['error' => 'ランクを変更する権限がありません。', 'notice' => ''];
        }
        $newRank = (int)($post['new_rank'] ?? 0);
        $defs = core_get_rank_definitions();
        if (!isset($defs[$newRank]) || !admin_can_assign_rank($myRank, $targetRank, $newRank)) {
            return ['error' => '指定された役職・ランクは付与できません。', 'notice' => ''];
        }
        $upd = $pdo->prepare('UPDATE accounts SET role_rank = :rk, updated_at = NOW(6) WHERE id = :id');
        $upd->execute([':rk' => $newRank, ':id' => $targetId]);
        $nextHonorific = ' 様';
        if (core_is_staff($newRank)) {
            $nextHonorific = '';
        }
        return ['error' => '', 'notice' => '口座番号 ' . $targetId . '（' . $targetNick . $nextHonorific . '）を「' . core_get_rank_label($newRank) . '」へ変更しました。'];
    }

    if ($action === 'temp_password') {
        if (!core_is_president($myRank)) {
            return ['error' => '仮パスワードの発行は頭取のみ実行できます。', 'notice' => ''];
        }
        if ((string)$target['status'] !== 'active') {
            return ['error' => '有効（active）な口座以外には仮パスワードを発行できません。', 'notice' => ''];
        }
        $tempPass = bin2hex(random_bytes(4));
        $upd = $pdo->prepare('UPDATE accounts SET auth_hash = :hash, must_change_password = 1, updated_at = NOW(6) WHERE id = :id');
        $upd->execute([':hash' => password_hash($tempPass, PASSWORD_DEFAULT), ':id' => $targetId]);
        return ['error' => '', 'notice' => $targetDisplay . ' の仮パスワードを発行しました：【 ' . $tempPass . ' 】（次回ログイン時に変更必須）'];
    }

    return ['error' => '不正な操作リクエストです。', 'notice' => ''];
}
