<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/nav.php';
require_once MODULES_DIR . '/core/view.php';
require_once MODULES_DIR . '/admin/view_ledger.php';

#[\NoDiscard]
function admin_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

#[\NoDiscard]
function admin_load_tpl(string $relPath): string
{
    $fullPath = TEMPLATES_DIR . $relPath;
    $content = is_file($fullPath) ? file_get_contents($fullPath) : false;
    if ($content === false) {
        throw new RuntimeException('Template not found: ' . $relPath);
    }
    return $content;
}

#[\NoDiscard]
function admin_fetch_accounts(PDO $pdo, string $search): array
{
    $baseSql = "SELECT a.id, a.nickname, a.role_rank, a.status, COALESCE(SUM(CASE WHEN l.subject_code = '2010' THEN CAST(l.credit_amount AS SIGNED) - CAST(l.debit_amount AS SIGNED) ELSE 0 END), 0) AS bal FROM accounts a LEFT JOIN ledger_entries l ON a.id = l.account_id ";
    $sql = '';
    $stmt = null;

    if ($search !== '') {
        $sql = $baseSql . 'WHERE a.id > 0 AND (a.id = :qid OR a.nickname LIKE :qname) GROUP BY a.id, a.nickname, a.role_rank, a.status ORDER BY a.id DESC LIMIT 200';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':qid' => ctype_digit($search) ? (int)$search : -1, ':qname' => '%' . strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    $sql = $baseSql . 'WHERE a.id > 0 GROUP BY a.id, a.nickname, a.role_rank, a.status ORDER BY a.id DESC LIMIT 200';
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

#[\NoDiscard]
function admin_build_rank_options(int $currentRank, int $myRank): string
{
    $defs = core_get_rank_definitions();
    $keys = array_keys($defs);
    $html = '';
    $i = 0;

    for ($i = 0; $i < count($keys); $i++) {
        if ((int)$keys[$i] < $myRank) {
            $html .= '<option value="' . (int)$keys[$i] . '"' . (((int)$keys[$i] === $currentRank) ? ' selected' : '') . '>' . admin_esc($defs[(int)$keys[$i]]['label']) . '</option>';
        }
    }
    return $html;
}

#[\NoDiscard]
function admin_build_rows_html(array $accounts, int $myRank, string $csrf): string
{
    $rowTpl = admin_load_tpl('/admin/account_row.html');
    $btnTpl = admin_load_tpl('/admin/status_action.html');
    $rowsHtml = '';
    $i = 0;
    $id = 0;
    $rk = 0;
    $nickEsc = '';
    $st = '';
    $roleCell = '';
    $actionHtml = '';

    if (count($accounts) === 0) {
        return '<tr><td colspan="6" class="table-empty">該当する口座がありません。</td></tr>';
    }
    for ($i = 0; $i < count($accounts); $i++) {
        $id = (int)$accounts[$i]['id'];
        $rk = (int)$accounts[$i]['role_rank'];
        $nickEsc = admin_esc((string)$accounts[$i]['nickname']);
        $st = (string)$accounts[$i]['status'];
        $roleCell = admin_esc(core_get_rank_label($rk));
        $actionHtml = '';
        if ($id > 1 && $myRank > 100 && $rk < $myRank) {
            $roleCell = '<form method="post" action="{{BASE_PATH}}/office" class="inline-form"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="action" value="role_rank"><input type="hidden" name="target_id" value="' . $id . '"><select name="new_rank">' . admin_build_rank_options($rk, $myRank) . '</select><button type="submit" class="btn-sub">変更</button></form>';
            $actionHtml = strtr($btnTpl, ['{{CSRF_TOKEN}}' => $csrf, '{{TARGET_ID}}' => (string)$id, '{{TARGET_NAME}}' => $nickEsc . (core_is_staff($rk) ? '' : ' 様'), '{{NEW_STATUS}}' => ($st === 'active') ? 'frozen' : 'active', '{{BTN_CLASS}}' => ($st === 'active') ? 'btn-freeze' : 'btn-approve', '{{BTN_LABEL}}' => ($st === 'pending') ? '承認する' : (($st === 'active') ? '凍結する' : '凍結解除')]);
        }
        $rowsHtml .= strtr($rowTpl, ['{{ID}}' => (string)$id, '{{NICKNAME}}' => $nickEsc, '{{ROLE}}' => $roleCell, '{{BALANCE}}' => number_format((int)$accounts[$i]['bal']), '{{STATUS_CLASS}}' => ($st === 'active') ? 'status-active' : (($st === 'pending') ? 'status-pending' : 'status-frozen'), '{{STATUS_LABEL}}' => ($st === 'active') ? '有効' : (($st === 'pending') ? '承認待ち' : '凍結中'), '{{ACTION_HTML}}' => $actionHtml]);
    }
    return $rowsHtml;
}

function admin_render_office(PDO $pdo, array $env, int $myRank, string $search, string $error, string $notice): void
{
    $csrf = admin_esc((string)($_SESSION['admin_csrf'] ?? ''));
    $totStmt = $pdo->query("SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id > 0 AND subject_code = '2010'");
    $totalSupply = $totStmt !== false ? (int)$totStmt->fetchColumn() : 0;
    $presStmt = $pdo->query("SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id = 1 AND subject_code = '2010'");
    $presSupply = $presStmt !== false ? (int)$presStmt->fetchColumn() : 0;
    $cntStmt = $pdo->query('SELECT COUNT(*) FROM accounts WHERE id > 0');
    $presidentBlock = core_is_president($myRank) ? strtr(admin_load_tpl('/admin/president_supply.html'), ['{{CSRF_TOKEN}}' => $csrf, '{{TOTAL_SUPPLY}}' => number_format($totalSupply), '{{ACCOUNT_COUNT}}' => number_format($cntStmt !== false ? (int)$cntStmt->fetchColumn() : 0), '{{PRES_SUPPLY}}' => number_format($presSupply), '{{USER_SUPPLY}}' => number_format($totalSupply - $presSupply)]) : '';
    core_render_layout($env, '銀行窓口（管理）', core_build_nav($myRank), strtr(admin_load_tpl('/admin/office.html'), ['{{ERROR_BLOCK}}' => $error !== '' ? '<div class="error">' . admin_esc($error) . '</div>' : '', '{{NOTICE_BLOCK}}' => $notice !== '' ? '<div class="notice">' . admin_esc($notice) . '</div>' : '', '{{PRESIDENT_BLOCK}}' => $presidentBlock, '{{SEARCH}}' => admin_esc($search), '{{ACCOUNT_ROWS}}' => admin_build_rows_html(admin_fetch_accounts($pdo, $search), $myRank, $csrf)]), ['assets/admin/admin.css?v=1']);
}

