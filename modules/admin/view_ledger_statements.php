<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function admin_fmt_stmt_row(string $label, int $amount, string $cls = ''): string
{
    $tdCls = $cls !== '' ? 'num ' . $cls : 'num';
    return '<tr><td>' . admin_esc($label) . '</td><td class="' . $tdCls . '">' . number_format($amount) . ' 円</td></tr>';
}

#[\NoDiscard]
function admin_build_financial_statements(array $tbRows): string
{
    $rows = ['asset' => '', 'liability' => '', 'equity' => '', 'revenue' => '', 'expense' => ''];
    $sums = ['asset' => 0, 'liability' => 0, 'equity' => 0, 'revenue' => 0, 'expense' => 0];
    $depositYen = 0;
    $i = 0;
    $r = [];
    $cat = '';
    $code = '';
    $db = 0;
    $cr = 0;
    $bal = 0;
    $netIncome = 0;
    $totalEquity = 0;
    $totalLiabEq = 0;
    $equityRatio = '0.00%';
    $netCls = '';
    $kpiNetCls = '';
    $emptyRow = '<tr><td colspan="2" class="table-empty">該当科目なし</td></tr>';
    $warnHtml = '';
    $vars = [];

    for ($i = 0; $i < count($tbRows); $i++) {
        $r = $tbRows[$i];
        $cat = (string)$r['category'];
        $code = (string)$r['subject_code'];
        $db = (int)$r['db_sum'];
        $cr = (int)$r['cr_sum'];
        $bal = ((string)$r['normal_side'] === 'debit') ? ($db - $cr) : ($cr - $db);
        if (!isset($sums[$cat])) {
            continue;
        }
        $sums[$cat] += $bal;
        $rows[$cat] .= admin_fmt_stmt_row($code . ' ' . (string)$r['subject_name'], $bal);
        if ($code === '2010') {
            $depositYen = $bal;
        }
    }

    $netIncome = $sums['revenue'] - $sums['expense'];
    $totalEquity = $sums['equity'] + $netIncome;
    $totalLiabEq = $sums['liability'] + $totalEquity;
    $equityRatio = ($sums['asset'] > 0) ? number_format(($totalEquity / $sums['asset']) * 100, 2) . '%' : '0.00%';
    $netCls = $netIncome >= 0 ? 'amount-credit' : 'amount-debit';
    $kpiNetCls = $netIncome >= 0 ? 'kpi-accent' : 'kpi-danger';

    if ($sums['asset'] !== $totalLiabEq) {
        $warnHtml = '<div class="error">【警告】貸借対照表の資産合計と負債・純資産合計が一致していません（差額: ' . number_format(abs($sums['asset'] - $totalLiabEq)) . ' 円）。</div>';
    }

    $vars = [
        '{{KPI_TOTAL_ASSETS}}' => number_format($sums['asset']) . ' 円',
        '{{KPI_CUSTOMER_DEPOSITS}}' => number_format($depositYen) . ' 円',
        '{{KPI_NET_INCOME}}' => number_format($netIncome) . ' 円',
        '{{KPI_NET_INCOME_CLS}}' => $kpiNetCls,
        '{{KPI_EQUITY_RATIO}}' => $equityRatio,
        '{{BS_ASSET_ROWS}}' => $rows['asset'] !== '' ? $rows['asset'] : $emptyRow,
        '{{BS_TOTAL_ASSETS}}' => number_format($sums['asset']) . ' 円',
        '{{BS_LIAB_ROWS}}' => $rows['liability'] !== '' ? $rows['liability'] : $emptyRow,
        '{{BS_TOTAL_LIAB}}' => number_format($sums['liability']) . ' 円',
        '{{BS_EQUITY_ROWS}}' => $rows['equity'] . admin_fmt_stmt_row('当期純利益（未処分利益）', $netIncome, $netCls),
        '{{BS_TOTAL_EQUITY}}' => number_format($totalEquity) . ' 円',
        '{{BS_TOTAL_LIAB_EQ}}' => number_format($totalLiabEq) . ' 円',
        '{{PL_REV_ROWS}}' => $rows['revenue'] !== '' ? $rows['revenue'] : $emptyRow,
        '{{PL_TOTAL_REV}}' => number_format($sums['revenue']) . ' 円',
        '{{PL_EXP_ROWS}}' => $rows['expense'] !== '' ? $rows['expense'] : $emptyRow,
        '{{PL_TOTAL_EXP}}' => number_format($sums['expense']) . ' 円',
        '{{PL_NET_INCOME}}' => number_format($netIncome) . ' 円',
        '{{PL_NET_INCOME_CLS}}' => $netCls,
    ];

    return $warnHtml . strtr(admin_load_tpl('/admin/ledger_statements.html'), $vars);
}
