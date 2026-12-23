<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function bank_render_passbook_screen(PDO $pdo, array $env, int $accountId, int $pageNum): void
{
    $info = bank_fetch_account_summary($pdo, $accountId);
    $roleRank = $info['roleRank'];
    $balance = $info['balance'];
    $unit = core_get_currency_unit($env);
    $passbookTpl = bank_load_tpl('/bank/passbook.html');
    $mainBlock = bank_extract_block($passbookTpl, 'PASSBOOK_MAIN');
    $rowBlock = bank_extract_block($passbookTpl, 'HISTORY_ROW');

    $sqlCount = "SELECT COUNT(*) FROM ledger_entries WHERE account_id = :id AND subject_code = '2010'";
    $stmtCount = $pdo->prepare($sqlCount);
    $stmtCount->execute([':id' => $accountId]);
    $totalPages = max(1, (int)ceil((int)$stmtCount->fetchColumn() / 10));
    $currentPage = max(1, min($pageNum, $totalPages));

    $sqlRows = <<<SQL
SELECT l.created_at, l.counterparty_id, l.debit_amount, l.credit_amount, a.nickname AS cp_name, g.memo
FROM ledger_entries l
LEFT JOIN accounts a ON l.counterparty_id = a.id
LEFT JOIN tx_groups g ON l.tx_group_id = g.id
WHERE l.account_id = :id AND l.subject_code = '2010'
ORDER BY l.id DESC
LIMIT 10 OFFSET :off
SQL;
    $stmtRows = $pdo->prepare($sqlRows);
    $stmtRows->bindValue(':id', $accountId, PDO::PARAM_INT);
    $stmtRows->bindValue(':off', ($currentPage - 1) * 10, PDO::PARAM_INT);
    $stmtRows->execute();
    $rows = $stmtRows->fetchAll(PDO::FETCH_ASSOC);

    $tableVars = [
        '{{BASE_PATH}}'     => bank_esc(bank_get_base_path()),
        '{{ACCOUNT_NO}}'    => (string)$accountId,
        '{{BALANCE}}'       => $balance,
        '{{CURRENCY_UNIT}}' => bank_esc($unit),
        '{{HISTORY_ROWS}}'  => bank_build_history_rows($rows, $rowBlock, $unit),
        '{{PAGINATION}}'    => bank_build_pager_html($currentPage, $totalPages),
    ];
    $table = strtr($mainBlock, $tableVars);

    $body = bank_build_mode_tabs('passbook') . $table;
    $extraJs = [
        'assets/bank/qr_my.js',
        'assets/bank/home_widgets.js',
    ];
    core_render_layout($env, '通帳', bank_build_nav($roleRank), $body, [], $extraJs);
}

#[\NoDiscard]
function bank_build_history_rows(array $rows, string $rowTpl, string $currencyUnit = '円'): string
{
    $count = count($rows);
    if ($count === 0) {
        return '<tr><td colspan="6" class="text-sub">まだ取引履歴がありません。</td></tr>';
    }

    $basePath = bank_esc(bank_get_base_path());
    $unitEsc = bank_esc($currencyUnit);
    $html = '';

    for ($i = 0; $i < $count; $i++) {
        $cpId = (int)$rows[$i]['counterparty_id'];
        $credit = (int)$rows[$i]['credit_amount'];

        $resendHtml = '-';
        if ($cpId > 1) {
            $resendHtml = '<a href="' . $basePath . '/home?to=' . $cpId . '" class="btn-sm">再送金</a>';
        }

        $cpName = '中央発券勘定';
        if ($cpId !== 0) {
            $cpName = '不明';
            if (isset($rows[$i]['cp_name']) && is_string($rows[$i]['cp_name'])) {
                $cpName = $rows[$i]['cp_name'];
            }
        }

        if ($credit > 0) {
            $amountClass = 'text-right ok';
            $amountText = '+' . number_format($credit) . ' ' . $unitEsc;
        } else {
            $amountClass = 'text-right err';
            $amountText = '-' . number_format((int)$rows[$i]['debit_amount']) . ' ' . $unitEsc;
        }

        $memoText = '';
        if (isset($rows[$i]['memo']) && is_string($rows[$i]['memo'])) {
            $memoText = $rows[$i]['memo'];
        }

        $rowVars = [
            '{{CREATED_AT}}'        => bank_esc(substr((string)$rows[$i]['created_at'], 0, 16)),
            '{{COUNTERPARTY_ID}}'   => (string)$cpId,
            '{{COUNTERPARTY_NAME}}' => bank_esc($cpName),
            '{{AMOUNT_CLASS}}'      => $amountClass,
            '{{AMOUNT_TEXT}}'       => $amountText,
            '{{MEMO}}'              => bank_esc($memoText),
            '{{RESEND_ACTION}}'     => $resendHtml,
        ];
        $html .= strtr($rowTpl, $rowVars);
    }
    return $html;
}

#[\NoDiscard]
function bank_build_pager_html(int $currentPage, int $totalPages): string
{
    if ($totalPages <= 1) {
        return '';
    }

    $basePath = bank_esc(bank_get_base_path());
    $html = '<div class="row">';
    $prevShown = true;

    if ($currentPage > 1) {
        $html .= '<a href="' . $basePath . '/passbook?pg=' . ($currentPage - 1) . '">&lt; 前へ</a> ';
    }
    for ($p = 1; $p <= $totalPages; $p++) {
        if ($p === 1 || $p === $totalPages || abs($p - $currentPage) <= 2) {
            if ($p === $currentPage) {
                $html .= '<strong>' . $p . '</strong> ';
            } else {
                $html .= '<a href="' . $basePath . '/passbook?pg=' . $p . '">' . $p . '</a> ';
            }
            $prevShown = true;
        } elseif ($prevShown) {
            $html .= '... ';
            $prevShown = false;
        }
    }
    if ($currentPage < $totalPages) {
        $html .= '<a href="' . $basePath . '/passbook?pg=' . ($currentPage + 1) . '">次へ &gt;</a>';
    }
    return $html . '</div>';
}
