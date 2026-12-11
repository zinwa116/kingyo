<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function system_rank_protected_keys(): array
{
    return [-30, -20, -10, 0, 100, 200, 300, 400, 1000];
}

#[\NoDiscard]
function system_rank_group_for(int $rv): string
{
    if ($rv < 0) {
        return 'restricted';
    }
    if ($rv < 100) {
        return 'customer';
    }
    if ($rv < 200) {
        return 'helper';
    }
    if ($rv < 1000) {
        return 'staff';
    }
    return 'executive';
}

#[\NoDiscard]
function system_handle_rank_post(PDO $pdo, string $action, array $post): array
{
    $sq = core_rank_sqlite();

    if ($action === 'rank_save') {
        $rv = filter_var($post['rank_value'] ?? null, FILTER_VALIDATE_INT);
        $label = trim((string)($post['label'] ?? ''));
        $fee = filter_var($post['fee'] ?? 0, FILTER_VALIDATE_INT);
        $show = 0;
        if (isset($post['show_badge'])) {
            $show = 1;
        }
        $bg = trim((string)($post['bg_color'] ?? '#0f766e'));
        $fg = trim((string)($post['text_color'] ?? '#ffffff'));

        if ($rv === false || $label === '' || mb_strlen($label, 'UTF-8') > 20 || $fee === false || $fee < 0 || $fee > 1000000) {
            return ['error' => '肩書名（1〜20文字）と送金手数料（0以上の整数）を正しく入力してください。', 'notice' => ''];
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $bg) || !preg_match('/^#[0-9a-fA-F]{6}$/', $fg)) {
            return ['error' => 'バッジの色指定が不正です。', 'notice' => ''];
        }

        $stmt = $sq->prepare('UPDATE ranks SET label = :l, fee = :f, show_badge = :s, bg_color = :bg, text_color = :fg WHERE rank_value = :rv');
        $stmt->execute([':l' => $label, ':f' => $fee, ':s' => $show, ':bg' => $bg, ':fg' => $fg, ':rv' => $rv]);
        (void)core_load_ranks_from_store(true);
        return ['error' => '', 'notice' => '肩書「' . $label . '」の設定を保存しました。'];
    }

    if ($action === 'rank_add') {
        $rv = filter_var($post['rank_value'] ?? null, FILTER_VALIDATE_INT);
        $label = trim((string)($post['label'] ?? ''));
        $fee = filter_var($post['fee'] ?? 0, FILTER_VALIDATE_INT);
        $show = 0;
        if (isset($post['show_badge'])) {
            $show = 1;
        }
        $bg = trim((string)($post['bg_color'] ?? '#0f766e'));
        $fg = trim((string)($post['text_color'] ?? '#ffffff'));

        if ($rv === false || $rv < -99 || $rv > 9999 || $label === '' || mb_strlen($label, 'UTF-8') > 20 || $fee === false || $fee < 0 || $fee > 1000000) {
            return ['error' => 'ランク値（-99〜9999の整数）・肩書名（20文字以内）・手数料（0以上）を正しく入力してください。', 'notice' => ''];
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $bg) || !preg_match('/^#[0-9a-fA-F]{6}$/', $fg)) {
            return ['error' => 'バッジの色指定が不正です。', 'notice' => ''];
        }

        $chk = $sq->prepare('SELECT COUNT(*) FROM ranks WHERE rank_value = :rv');
        $chk->execute([':rv' => $rv]);
        if ((int)$chk->fetchColumn() > 0) {
            return ['error' => 'ランク値「' . $rv . '」はすでに登録されています。別の数値を指定してください。', 'notice' => ''];
        }

        $ins = $sq->prepare('INSERT INTO ranks (rank_value, label, group_name, fee, show_badge, bg_color, text_color) VALUES (:rv, :l, :g, :f, :s, :bg, :fg)');
        $ins->execute([':rv' => $rv, ':l' => $label, ':g' => system_rank_group_for($rv), ':f' => $fee, ':s' => $show, ':bg' => $bg, ':fg' => $fg]);
        (void)core_load_ranks_from_store(true);
        return ['error' => '', 'notice' => '新しい肩書「' . $label . '（' . $rv . '）」を追加しました。'];
    }

    if ($action === 'rank_delete') {
        $rv = filter_var($post['rank_value'] ?? null, FILTER_VALIDATE_INT);
        if ($rv === false || in_array($rv, system_rank_protected_keys(), true)) {
            return ['error' => 'システム基本ランクは削除できません。肩書名や手数料の変更・バッジ非表示をご利用ください。', 'notice' => ''];
        }
        $used = $pdo->prepare('SELECT COUNT(*) FROM accounts WHERE role_rank = :rv');
        $used->execute([':rv' => $rv]);
        if ((int)$used->fetchColumn() > 0) {
            return ['error' => 'この肩書が設定されている口座が存在するため削除できません。先に口座のランクを変更してください。', 'notice' => ''];
        }
        $del = $sq->prepare('DELETE FROM ranks WHERE rank_value = :rv');
        $del->execute([':rv' => $rv]);
        (void)core_load_ranks_from_store(true);
        return ['error' => '', 'notice' => 'ランク値 ' . $rv . ' の肩書を削除しました。'];
    }

    return ['error' => '不正な操作リクエストです。', 'notice' => ''];
}

