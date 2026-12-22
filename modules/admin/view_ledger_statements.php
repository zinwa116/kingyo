<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function admin_fmt_stmt_row(string $label, int $amount, string $cls = '', string $currencyUnit = '円'): string
{
    $tdCls = 'text-right';
    if ($cls !== '') {
        $tdCls = 'text-right ' . $cls;
    }
    return '<tr><td>' . admin_esc($label) . '</td><td class="' . $tdCls . '">' . number_format($amount) . ' ' . admin_esc($currencyUnit) . '</td></tr>';
}

#[\NoDiscard]
function admin_build_financial_statements(string $rawLedgerTpl, array $tbRows, string $currencyUnit = '円'): string
{
    $unitEsc = admin_esc($currencyUnit);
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
    $netCls = 'ok';
    $kpiNetCls = 'ok';
    $emptyRow = '<tr><td colspan="2" class="text-center text-sub">該当科目なし</td></tr>';
    $warnHtml = '';
    $vars = [];

    for ($i = 0; $i < count($tbRows); $i++) {
        $r = $tbRows[$i];
        $cat = (string)$r['category'];
        $code = (string)$r['subject_code'];
        $db = (int)$r['db_sum'];
        $cr = (int)$r['cr_sum'];

        if ((string)$r['normal_side'] === 'debit') {
            $bal = $db - $cr;
        } else {
            $bal = $cr - $db;
        }

        if (!isset($sums[$cat])) {
            continue;
        }
        $sums[$cat] += $bal;
        $rows[$cat] .= admin_fmt_stmt_row($code . ' ' . (string)$r['subject_name'], $bal, '', $currencyUnit);
        if ($code === '2010') {
            $depositYen = $bal;
        }
    }

    $netIncome = $sums['revenue'] - $sums['expense'];
    $totalEquity = $sums['equity'] + $netIncome;
    $totalLiabEq = $sums['liability'] + $totalEquity;

    if ($sums['asset'] > 0) {
        $equityRatio = number_format(($totalEquity / $sums['asset']) * 100, 2) . '%';
    }
    if ($netIncome < 0) {
        $netCls = 'err';
        $kpiNetCls = 'err';
    }

    if ($sums['asset'] !== $totalLiabEq) {
        $warnHtml = '<div class="error">【警告】貸借対照表の資産合計と負債・純資産合計が一致していません（差額: ' . number_format(abs($sums['asset'] - $totalLiabEq)) . ' ' . $unitEsc . '）。</div>';
    }

    $assetRows = $emptyRow;
    if ($rows['asset'] !== '') {
        $assetRows = $rows['asset'];
    }

    $liabRows = $emptyRow;
    if ($rows['liability'] !== '') {
        $liabRows = $rows['liability'];
    }

    $revRows = $emptyRow;
    if ($rows['revenue'] !== '') {
        $revRows = $rows['revenue'];
    }

    $expRows = $emptyRow;
    if ($rows['expense'] !== '') {
        $expRows = $rows['expense'];
    }

    $vars = [
        '{{KPI_TOTAL_ASSETS}}'      => number_format($sums['asset']) . ' ' . $unitEsc,
        '{{KPI_CUSTOMER_DEPOSITS}}' => number_format($depositYen) . ' ' . $unitEsc,
        '{{KPI_NET_INCOME}}'        => number_format($netIncome) . ' ' . $unitEsc,
        '{{KPI_NET_INCOME_CLS}}'    => $kpiNetCls,
        '{{KPI_EQUITY_RATIO}}'      => $equityRatio,
        '{{BS_ASSET_ROWS}}'         => $assetRows,
        '{{BS_TOTAL_ASSETS}}'       => number_format($sums['asset']) . ' ' . $unitEsc,
        '{{BS_LIAB_ROWS}}'          => $liabRows,
        '{{BS_TOTAL_LIAB}}'         => number_format($sums['liability']) . ' ' . $unitEsc,
        '{{BS_EQUITY_ROWS}}'        => $rows['equity'] . admin_fmt_stmt_row('当期純利益（未処分利益）', $netIncome, $netCls, $currencyUnit),
        '{{BS_TOTAL_EQUITY}}'       => number_format($totalEquity) . ' ' . $unitEsc,
        '{{BS_TOTAL_LIAB_EQ}}'      => number_format($totalLiabEq) . ' ' . $unitEsc,
        '{{PL_REV_ROWS}}'           => $revRows,
        '{{PL_TOTAL_REV}}'          => number_format($sums['revenue']) . ' ' . $unitEsc,
        '{{PL_EXP_ROWS}}'           => $expRows,
        '{{PL_TOTAL_EXP}}'          => number_format($sums['expense']) . ' ' . $unitEsc,
        '{{PL_NET_INCOME}}'         => number_format($netIncome) . ' ' . $unitEsc,
        '{{PL_NET_INCOME_CLS}}'     => $netCls,
    ];

    return $warnHtml . strtr(admin_extract_block($rawLedgerTpl, 'FINANCIAL_STATEMENTS'), $vars);
}
