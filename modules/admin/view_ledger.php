<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/admin/view_ledger_statements.php';

#[\NoDiscard]
function admin_build_ledger_pager(int $page, int $totalPages, int $totalCount, string $basePath): string
{
    if ($totalPages <= 1) {
        return '';
    }

    if ($page > 1) {
        $prev = '<a class="btn-sub btn-sm" href="' . $basePath . '/ledger?page=' . ($page - 1) . '">← 前へ</a>';
    } else {
        $prev = '<span class="text-muted">← 前へ</span>';
    }

    if ($page < $totalPages) {
        $next = '<a class="btn-sub btn-sm" href="' . $basePath . '/ledger?page=' . ($page + 1) . '">次へ →</a>';
    } else {
        $next = '<span class="text-muted">次へ →</span>';
    }

    $info = '<span class="text-muted">' . $page . ' / ' . $totalPages . ' ページ（全 ' . number_format($totalCount) . ' 件）</span>';
    return '<div class="pager">' . $prev . $info . $next . '</div>';
}

#[\NoDiscard]
function admin_build_entries_card(PDO $pdo, string $basePath, string $currencyUnit = '円'): string
{
    $unitEsc = admin_esc($currencyUnit);
    $cntStmt = $pdo->query('SELECT COUNT(*) FROM ledger_entries');
    $totalCount = ($cntStmt !== false) ? (int)$cntStmt->fetchColumn() : 0;

    $perPage = 30;
    $totalPages = max(1, (int)ceil($totalCount / $perPage));
    $rawPage = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
    $page = max(1, min($totalPages, ctype_digit($rawPage) ? (int)$rawPage : 1));

    $sql = <<<SQL
SELECT l.id, g.business_date, g.tx_type, l.subject_code, s.subject_name, l.account_id, l.debit_amount, l.credit_amount
FROM ledger_entries l
INNER JOIN tx_groups g ON l.tx_group_id = g.id
INNER JOIN account_subjects s ON l.subject_code = s.subject_code
ORDER BY l.id DESC
LIMIT :lim OFFSET :off
SQL;
    $entStmt = $pdo->prepare($sql);
    $entStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $entStmt->bindValue(':off', ($page - 1) * $perPage, PDO::PARAM_INT);
    $entStmt->execute();
    $entries = $entStmt->fetchAll(PDO::FETCH_ASSOC);

    $entHtml = '';
    for ($i = 0; $i < count($entries); $i++) {
        $row = $entries[$i];
        $entHtml .= '<tr>'
            . '<td>' . admin_esc((string)$row['business_date']) . ' [' . admin_esc((string)$row['tx_type']) . ']</td>'
            . '<td>' . admin_esc((string)$row['subject_code']) . ' ' . admin_esc((string)$row['subject_name']) . '</td>'
            . '<td>' . (int)$row['account_id'] . '</td>'
            . '<td class="num">' . number_format((int)$row['debit_amount']) . ' ' . $unitEsc . '</td>'
            . '<td class="num">' . number_format((int)$row['credit_amount']) . ' ' . $unitEsc . '</td>'
            . '</tr>';
    }

    $cardVars = [
        '{{BASE_PATH}}'   => $basePath,
        '{{ENTRY_ROWS}}'  => $entHtml,
        '{{ENTRY_PAGER}}' => admin_build_ledger_pager($page, $totalPages, $totalCount, $basePath),
    ];
    return strtr(admin_load_tpl('/admin/ledger_entries_card.html'), $cardVars);
}

function admin_render_ledger(PDO $pdo, array $env, int $myRank, string $error, string $notice): void
{
    $basePath = admin_esc(admin_get_base_path());
    $csrf = admin_esc((string)($_SESSION['admin_csrf'] ?? ''));
    $unit = core_get_currency_unit($env);
    $unitEsc = admin_esc($unit);

    $sql = <<<SQL
SELECT s.subject_code, s.subject_name, s.category, s.normal_side,
       COALESCE(SUM(l.debit_amount), 0) AS db_sum,
       COALESCE(SUM(l.credit_amount), 0) AS cr_sum
FROM account_subjects s
LEFT JOIN ledger_entries l ON s.subject_code = l.subject_code
GROUP BY s.subject_code, s.subject_name, s.category, s.normal_side
ORDER BY s.subject_code ASC
SQL;
    $tbStmt = $pdo->query($sql);
    $tbRows = ($tbStmt !== false) ? $tbStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $tbHtml = '';
    $totDb = 0;
    $totCr = 0;

    for ($i = 0; $i < count($tbRows); $i++) {
        $db = (int)$tbRows[$i]['db_sum'];
        $cr = (int)$tbRows[$i]['cr_sum'];
        $totDb += $db;
        $totCr += $cr;
        $bal = ($tbRows[$i]['normal_side'] === 'debit') ? ($db - $cr) : ($cr - $db);

        $tbHtml .= '<tr>'
            . '<td>' . admin_esc((string)$tbRows[$i]['subject_code']) . ' ' . admin_esc((string)$tbRows[$i]['subject_name']) . '</td>'
            . '<td class="num">' . number_format($db) . ' ' . $unitEsc . '</td>'
            . '<td class="num">' . number_format($cr) . ' ' . $unitEsc . '</td>'
            . '<td class="num"><strong>' . number_format($bal) . ' ' . $unitEsc . '</strong></td>'
            . '</tr>';
    }

    if ($totDb !== $totCr) {
        $error = trim($error . ' 【警告】試算表の貸借が一致していません（差額: ' . number_format(abs($totDb - $totCr)) . ' ' . $unit . '）。');
    }

    $clsStmt = $pdo->query('SELECT business_date, total_deposit_yen, closing_hash FROM daily_closings ORDER BY business_date DESC LIMIT 10');
    $closings = ($clsStmt !== false) ? $clsStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $clsHtml = '';
    for ($i = 0; $i < count($closings); $i++) {
        $clsHtml .= '<tr>'
            . '<td>' . admin_esc((string)$closings[$i]['business_date']) . '</td>'
            . '<td class="num">' . number_format((int)$closings[$i]['total_deposit_yen']) . ' ' . $unitEsc . '</td>'
            . '<td><code>' . admin_esc(substr((string)$closings[$i]['closing_hash'], 0, 24)) . '...</code></td>'
            . '</tr>';
    }

    $dateStmt = $pdo->query("SELECT DATE_FORMAT(NOW(6), '%Y-%m-%d')");
    $today = ($dateStmt !== false) ? (string)$dateStmt->fetchColumn() : date('Y-m-d');

    $closeForm = '';
    $entriesCard = '';
    if ($myRank >= 400) {
        $closeVars = [
            '{{BASE_PATH}}'  => $basePath,
            '{{CSRF_TOKEN}}' => $csrf,
            '{{TODAY}}'      => admin_esc($today),
        ];
        $closeForm = strtr(admin_load_tpl('/admin/daily_close_form.html'), $closeVars);
        $entriesCard = admin_build_entries_card($pdo, $basePath, $unit);
    }

    $reportVars = [
        '{{BASE_PATH}}'            => $basePath,
        '{{ERROR_BLOCK}}'          => ($error !== '') ? '<div class="error">' . admin_esc($error) . '</div>' : '',
        '{{NOTICE_BLOCK}}'         => ($notice !== '') ? '<div class="notice">' . admin_esc($notice) . '</div>' : '',
        '{{FINANCIAL_STATEMENTS}}' => admin_build_financial_statements($tbRows, $unit),
        '{{TB_ROWS}}'              => $tbHtml,
        '{{TOT_DEBIT}}'            => number_format($totDb),
        '{{TOT_CREDIT}}'           => number_format($totCr),
        '{{CURRENCY_UNIT}}'        => $unitEsc,
        '{{CLOSE_FORM}}'           => $closeForm,
        '{{CLOSING_ROWS}}'         => ($clsHtml !== '') ? $clsHtml : '<tr><td colspan="3">確定済み日次締めはありません。</td></tr>',
        '{{ENTRIES_CARD}}'         => $entriesCard,
    ];
    $body = strtr(admin_load_tpl('/admin/ledger_report.html'), $reportVars);

    $extraCss = [
        'assets/admin/admin.css?v=1',
        'assets/admin/tables.css?v=1',
    ];
    core_render_layout($env, '決算書・総勘定元帳', core_build_nav($myRank), $body, $extraCss);
}

