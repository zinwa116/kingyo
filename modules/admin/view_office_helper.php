<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function admin_can_assign_rank(int $myRank, int $targetCurrentRank, int $nextRank): bool
{
    if ($myRank < 200 || $targetCurrentRank >= $myRank || $nextRank >= $myRank) {
        return false;
    }
    if ($myRank < 300) {
        if ($targetCurrentRank < 0 || $targetCurrentRank >= 100) {
            return false;
        }
        return $nextRank >= 0 && $nextRank <= 30;
    }
    return true;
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
        if (admin_can_assign_rank($myRank, $currentRank, $rk)) {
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
function admin_build_rows_html(string $rawOfficeTpl, array $accounts, int $myRank, string $csrf, string $basePath, string $currencyUnit = '円'): string
{
    if (count($accounts) === 0) {
        return '<tr><td colspan="6" class="text-center text-sub">該当する口座がありません。</td></tr>';
    }

    $rowTpl = admin_extract_block($rawOfficeTpl, 'ACCOUNT_ROW');
    $btnTpl = admin_extract_block($rawOfficeTpl, 'STATUS_ACTION');
    $isPres = core_is_president($myRank);
    $isIntern = ($myRank >= 100 && $myRank < 200);
    $unitEsc = admin_esc($currencyUnit);
    $rowsHtml = '';

    foreach ($accounts as $acc) {
        $id = (int)$acc['id'];
        $rk = (int)$acc['role_rank'];
        $st = (string)$acc['status'];
        $nickEsc = admin_esc((string)$acc['nickname']);

        $nickCell = $nickEsc;
        if ($isPres) {
            $nickCell = $nickEsc . '<br><span class="text-sub">ID: ' . admin_esc((string)($acc['login_id'] ?? '')) . '</span>';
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
                $actionHtml = '<form method="post" action="' . $basePath . '/office" class="inline-row mb-0" data-confirm="口座番号 ' . $id . '（' . $targetLabel . '）の新規口座を承認しますか？">'
                    . '<input type="hidden" name="csrf_token" value="' . $csrf . '">'
                    . '<input type="hidden" name="action" value="status">'
                    . '<input type="hidden" name="target_id" value="' . $id . '">'
                    . '<input type="hidden" name="new_status" value="active">'
                    . '<button type="submit" class="btn-sm btn-ok" aria-label="口座番号 ' . $id . '（' . $targetLabel . '）を承認する">承認する</button>'
                    . '</form>';
            } elseif ($myRank >= 200) {
                $optionsHtml = admin_build_rank_options($rk, $myRank);
                if ($optionsHtml !== '') {
                    $roleCell = '<form method="post" action="' . $basePath . '/office" class="inline-row mb-0" data-confirm="口座番号 ' . $id . '（' . $targetLabel . '）の役割を変更しますか？">'
                        . '<input type="hidden" name="csrf_token" value="' . $csrf . '">'
                        . '<input type="hidden" name="action" value="role_rank">'
                        . '<input type="hidden" name="target_id" value="' . $id . '">'
                        . '<select name="new_rank" class="mb-0" aria-label="口座番号 ' . $id . '（' . $targetLabel . '）の役割">' . $optionsHtml . '</select>'
                        . '<button type="submit" class="btn-sm">変更</button>'
                        . '</form>';
                }

                if ($st === 'pending') {
                    $btnClass = 'btn-sm btn-ok';
                    $btnLabel = '承認する';
                    $newStatus = 'active';
                } elseif ($st === 'active') {
                    $btnClass = 'btn-sm btn-danger';
                    $btnLabel = '凍結する';
                    $newStatus = 'frozen';
                } else {
                    $btnClass = 'btn-sm btn-primary';
                    $btnLabel = '凍結解除';
                    $newStatus = 'active';
                }

                if ($isPres) {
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
                } else {
                    $actionHtml = '<form method="post" action="' . $basePath . '/office" class="inline-row mb-0" data-confirm="口座番号 ' . $id . '（' . $targetLabel . '）を「' . $btnLabel . '」にしますか？">'
                        . '<input type="hidden" name="csrf_token" value="' . $csrf . '">'
                        . '<input type="hidden" name="action" value="status">'
                        . '<input type="hidden" name="target_id" value="' . $id . '">'
                        . '<input type="hidden" name="new_status" value="' . $newStatus . '">'
                        . '<button type="submit" class="' . $btnClass . '" aria-label="口座番号 ' . $id . '（' . $targetLabel . '）を' . $btnLabel . '">' . $btnLabel . '</button>'
                        . '</form>';
                }
            }
        }

        if ($id === 1) {
            $statusClass = 'badge';
            $statusLabel = '金庫専用';
        } elseif ($st === 'active') {
            $statusClass = 'badge ok';
            $statusLabel = '有効';
        } elseif ($st === 'pending') {
            $statusClass = 'badge';
            $statusLabel = '承認待ち';
        } else {
            $statusClass = 'badge err';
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
