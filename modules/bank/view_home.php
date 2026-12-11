<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function bank_load_tpl(string $relPath): string
{
    $fullPath = TEMPLATES_DIR . $relPath;
    $content = is_file($fullPath) ? file_get_contents($fullPath) : false;
    if ($content === false) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    return $content;
}

function bank_render_home_screen(PDO $pdo, array $env, int $accountId, int $pageNum, string $error, string $notice): void
{
    $sql = '';
    $stmt = null;
    $acc = false;
    $nickname = '';
    $roleRank = 0;
    $fee = 0;
    $feeText = '';
    $balance = '0';
    $totalPages = 1;
    $currentPage = 1;
    $rows = [];
    $summary = '';
    $transfer = '';
    $table = '';
    $scripts = '';

    $sql = 'SELECT nickname, role_rank FROM accounts WHERE id = :id LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $accountId]);
    $acc = $stmt->fetch(PDO::FETCH_ASSOC);
    $nickname = bank_esc($acc !== false ? (string)$acc['nickname'] : (string)($_SESSION['nickname'] ?? ''));
    $roleRank = $acc !== false ? (int)$acc['role_rank'] : (int)($_SESSION['role_rank'] ?? 0);

    $fee = core_get_transfer_fee_yen($roleRank);
    $feeText = ($fee > 0) ? ('送金手数料：' . number_format($fee) . ' 円') : '送金手数料：無料';

    $sql = "SELECT COALESCE(SUM(credit_amount), 0) - COALESCE(SUM(debit_amount), 0) FROM ledger_entries WHERE account_id = :id AND subject_code = '2010'";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $accountId]);
    $balance = number_format((int)$stmt->fetchColumn());

    $sql = "SELECT COUNT(*) FROM ledger_entries WHERE account_id = :id AND subject_code = '2010'";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':id' => $accountId]);
    $totalPages = max(1, (int)ceil((int)$stmt->fetchColumn() / 10));
    $currentPage = max(1, min($pageNum, $totalPages));

    $sql = "SELECT l.created_at, l.counterparty_id, l.debit_amount, l.credit_amount, a.nickname AS cp_name FROM ledger_entries l LEFT JOIN accounts a ON l.counterparty_id = a.id WHERE l.account_id = :id AND l.subject_code = '2010' ORDER BY l.id DESC LIMIT 10 OFFSET :off";
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':id', $accountId, PDO::PARAM_INT);
    $stmt->bindValue(':off', ($currentPage - 1) * 10, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $summary = strtr(bank_load_tpl('/bank/home_summary.html'), ['{{ERROR_BLOCK}}' => ($error !== '') ? '<div class="error">' . bank_esc($error) . '</div>' : '', '{{NOTICE_BLOCK}}' => ($notice !== '') ? '<div class="notice">' . bank_esc($notice) . '</div>' : '', '{{NICKNAME}}' => $nickname, '{{HONORIFIC}}' => core_is_staff($roleRank) ? '' : ' 様', '{{ACCOUNT_NO}}' => (string)$accountId, '{{BALANCE}}' => $balance, '{{RANK_CLASS}}' => bank_esc(core_get_rank_badge_class($roleRank)), '{{RANK_LABEL}}' => bank_esc(core_get_rank_label($roleRank)), '{{FEE_INFO}}' => bank_esc($feeText)]);
    $transfer = strtr(bank_load_tpl('/bank/transfer_form.html'), ['{{CSRF_TOKEN}}' => bank_esc((string)($_SESSION['bank_csrf'] ?? '')), '{{FEE_INFO}}' => bank_esc($feeText)]);
    $table = strtr(bank_load_tpl('/bank/history_table.html'), ['{{HISTORY_ROWS}}' => bank_build_history_rows($rows), '{{PAGINATION}}' => bank_build_pager_html($currentPage, $totalPages)]);
    $scripts = '<script src="{{BASE_PATH}}/assets/bank/bank.js?v=1"></script><script src="{{BASE_PATH}}/assets/bank/lookup.js?v=1"></script>';

    core_render_layout($env, 'マイページ', bank_build_nav($roleRank), '<div class="home-grid">' . $summary . $transfer . '</div>' . $table . $scripts, ['assets/bank/bank.css?v=1', 'assets/bank/badges.css?v=1']);
}

#[\NoDiscard]
function bank_build_history_rows(array $rows): string
{
    $count = count($rows);
    $rowTpl = '';
    $html = '';
    $i = 0;
    $cpId = 0;
    $credit = 0;

    if ($count === 0) {
        return '<tr><td colspan="5" class="table-empty">まだ取引履歴がありません。</td></tr>';
    }
    $rowTpl = bank_load_tpl('/bank/history_row.html');
    for ($i = 0; $i < $count; $i++) {
        $cpId = (int)$rows[$i]['counterparty_id'];
        $credit = (int)$rows[$i]['credit_amount'];
        $html .= strtr($rowTpl, ['{{CREATED_AT}}' => bank_esc(substr((string)$rows[$i]['created_at'], 0, 16)), '{{COUNTERPARTY_ID}}' => (string)$cpId, '{{COUNTERPARTY_NAME}}' => bank_esc(($cpId === 0) ? '中央発券勘定' : (string)($rows[$i]['cp_name'] ?? '不明')), '{{AMOUNT_CLASS}}' => ($credit > 0) ? 'amount-plus' : 'amount-minus', '{{AMOUNT_TEXT}}' => ($credit > 0) ? ('+' . number_format($credit) . ' 円') : ('-' . number_format((int)$rows[$i]['debit_amount']) . ' 円'), '{{RESEND_ACTION}}' => ($cpId > 0) ? '<button type="button" class="btn-resend" data-cp-id="' . $cpId . '">再送金</button>' : '-']);
    }
    return $html;
}

#[\NoDiscard]
function bank_build_pager_html(int $currentPage, int $totalPages): string
{
    $html = '<div class="pager">';
    $p = 1;
    $prevShown = true;

    if ($totalPages <= 1) {
        return '';
    }
    if ($currentPage > 1) {
        $html .= '<a href="{{BASE_PATH}}/home?pg=' . ($currentPage - 1) . '">&lt; 前へ</a> ';
    }
    for ($p = 1; $p <= $totalPages; $p++) {
        if ($p === 1 || $p === $totalPages || abs($p - $currentPage) <= 2) {
            $html .= ($p === $currentPage) ? ('<strong>' . $p . '</strong> ') : ('<a href="{{BASE_PATH}}/home?pg=' . $p . '">' . $p . '</a> ');
            $prevShown = true;
        } elseif ($prevShown) {
            $html .= '<span>...</span> ';
            $prevShown = false;
        }
    }
    if ($currentPage < $totalPages) {
        $html .= '<a href="{{BASE_PATH}}/home?pg=' . ($currentPage + 1) . '">次へ &gt;</a>';
    }
    return $html . '</div>';
}
