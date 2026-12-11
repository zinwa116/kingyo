<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function admin_fetch_accounts(PDO $pdo, string $search): array
{
    $baseSql = <<<SQL
SELECT a.id, a.login_id, a.nickname, a.role_rank, a.status,
       COALESCE(SUM(CASE WHEN l.subject_code = '2010' THEN CAST(l.credit_amount AS SIGNED) - CAST(l.debit_amount AS SIGNED) ELSE 0 END), 0) AS bal
FROM accounts a
LEFT JOIN ledger_entries l ON a.id = l.account_id
SQL;

    if ($search !== '') {
        $sql = $baseSql . ' WHERE a.id > 0 AND (a.id = :qid OR a.nickname LIKE :qname) GROUP BY a.id, a.login_id, a.nickname, a.role_rank, a.status ORDER BY a.id DESC LIMIT 200';
        $stmt = $pdo->prepare($sql);

        $qid = -1;
        if (ctype_digit($search)) {
            $qid = (int)$search;
        }
        $escapedSearch = strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);

        $stmt->execute([
            ':qid'   => $qid,
            ':qname' => '%' . $escapedSearch . '%',
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $sqlAll = $baseSql . ' WHERE a.id > 0 GROUP BY a.id, a.login_id, a.nickname, a.role_rank, a.status ORDER BY a.id DESC LIMIT 200';
    $stmt = $pdo->prepare($sqlAll);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

#[\NoDiscard]
function admin_build_rank_options(int $currentRank, int $myRank): string
{
    $defs = core_get_rank_definitions();
    $html = '';

    foreach ($defs as $rankKey => $def) {
        $rk = (int)$rankKey;
        if ($rk < $myRank) {
            $selectedAttr = '';
            if ($rk === $currentRank) {
                $selectedAttr = ' selected';
            }
            $html .= '<option value="' . $rk . '"' . $selectedAttr . '>' . admin_esc($def['label']) . '</option>';
        }
    }
    return $html;
}

#[\NoDiscard]
function admin_build_rows_html(array $accounts, int $myRank, string $csrf, string $basePath, string $currencyUnit = '円'): string
{
    if (count($accounts) === 0) {
        return '<tr><td colspan="6" class="table-empty">該当する口座がありません。</td></tr>';
    }

    $rowTpl = admin_load_tpl('/admin/account_row.html');
    $btnTpl = admin_load_tpl('/admin/status_action.html');
    $isPres = core_is_president($myRank);
    $isIntern = ($myRank === 100);
    $unitEsc = admin_esc($currencyUnit);
    $rowsHtml = '';

    foreach ($accounts as $acc) {
        $id = (int)$acc['id'];
        $rk = (int)$acc['role_rank'];
        $st = (string)$acc['status'];
        $nickEsc = admin_esc((string)$acc['nickname']);

        $nickCell = $nickEsc;
        if ($isPres) {
            $nickCell = $nickEsc . '<br><small class="text-muted">ID: ' . admin_esc((string)($acc['login_id'] ?? '')) . '</small>';
        }

        $roleCell = admin_esc(core_get_rank_label($rk));
        if ($id === 1) {
            $roleCell = 'システム金庫';
        }

        $balText = number_format((int)$acc['bal']) . ' ' . $unitEsc;
        if ($isIntern) {
            $balText = '-';
        }

        $honorific = ' 様';
        if (core_is_staff($rk)) {
            $honorific = '';
        }
        $targetLabel = $nickEsc . $honorific;

        $actionHtml = '';
        if ($id > 1 && $rk < $myRank) {
            if ($isIntern && $st === 'pending') {
                $actionHtml = '<form method="post" action="' . $basePath . '/office" class="inline-form" data-confirm="口座番号 ' . $id . '（' . $targetLabel . '）の新規口座を承認しますか？">'
                    . '<input type="hidden" name="csrf_token" value="' . $csrf . '">'
                    . '<input type="hidden" name="action" value="status">'
                    . '<input type="hidden" name="target_id" value="' . $id . '">'
                    . '<input type="hidden" name="new_status" value="active">'
                    . '<button type="submit" class="btn-accent" aria-label="口座番号 ' . $id . '（' . $targetLabel . '）を承認する">承認する</button>'
                    . '</form>';
            } elseif ($myRank >= 200) {
                $roleCell = '<form method="post" action="' . $basePath . '/office" class="inline-form">'
                    . '<input type="hidden" name="csrf_token" value="' . $csrf . '">'
                    . '<input type="hidden" name="action" value="role_rank">'
                    . '<input type="hidden" name="target_id" value="' . $id . '">'
                    . '<select name="new_rank">' . admin_build_rank_options($rk, $myRank) . '</select>'
                    . '<button type="submit">変更</button>'
                    . '</form>';

                if ($st === 'pending') {
                    $btnClass = 'btn-accent';
                    $btnLabel = '承認する';
                    $newStatus = 'active';
                } elseif ($st === 'active') {
                    $btnClass = 'btn-danger';
                    $btnLabel = '凍結する';
                    $newStatus = 'frozen';
                } else {
                    $btnClass = 'btn-sub';
                    $btnLabel = '凍結解除';
                    $newStatus = 'active';
                }

                $btnVars = [
                    '{{BASE_PATH}}'   => $basePath,
                    '{{CSRF_TOKEN}}'  => $csrf,
                    '{{TARGET_ID}}'   => (string)$id,
                    '{{TARGET_NAME}}' => $targetLabel,
                    '{{NEW_STATUS}}'  => $newStatus,
                    '{{BTN_CLASS}}'   => $btnClass,
                    '{{BTN_LABEL}}'   => $btnLabel,
                ];
                $actionHtml = strtr($btnTpl, $btnVars);
            }
        }

        if ($id === 1) {
            $statusClass = 'text-muted font-bold';
            $statusLabel = '金庫専用';
        } elseif ($st === 'active') {
            $statusClass = 'text-accent font-bold';
            $statusLabel = '有効';
        } elseif ($st === 'pending') {
            $statusClass = 'text-muted font-bold';
            $statusLabel = '承認待ち';
        } else {
            $statusClass = 'text-danger font-bold';
            $statusLabel = '凍結中';
        }

        $rowVars = [
            '{{BASE_PATH}}'    => $basePath,
            '{{ID}}'           => (string)$id,
            '{{NICKNAME}}'     => $nickCell,
            '{{ROLE}}'         => $roleCell,
            '{{BALANCE}}'      => $balText,
            '{{STATUS_CLASS}}' => $statusClass,
            '{{STATUS_LABEL}}' => $statusLabel,
            '{{ACTION_HTML}}'  => $actionHtml,
        ];
        $rowsHtml .= strtr($rowTpl, $rowVars);
    }

    return $rowsHtml;
}
