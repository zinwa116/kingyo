<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function bank_pop_receipt_html(PDO $pdo, int $accountId, string $myNickname, int $roleRank, string $currencyUnit = '円'): string
{
    if (!isset($_SESSION['last_receipt_tx_id'])) {
        return '';
    }
    $txId = (int)$_SESSION['last_receipt_tx_id'];
    unset($_SESSION['last_receipt_tx_id']);

    if ($txId <= 0 || $accountId <= 0) {
        return '';
    }

    $sql = <<<SQL
SELECT g.id AS tx_id, g.created_at, g.memo, l.counterparty_id, l.debit_amount, a.nickname AS cp_name
FROM tx_groups g
INNER JOIN ledger_entries l ON l.tx_group_id = g.id
LEFT JOIN accounts a ON a.id = l.counterparty_id
WHERE g.id = :tx_id
  AND l.account_id = :acc_id
  AND l.subject_code = '2010'
  AND l.debit_amount > 0
LIMIT 1
SQL;
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':tx_id', $txId, PDO::PARAM_INT);
    $stmt->bindValue(':acc_id', $accountId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false) {
        return '';
    }

    $homeTpl = bank_load_tpl('/bank/home.html');
    $cpId = (int)$row['counterparty_id'];
    $cpName = '中央発券勘定';
    if ($cpId !== 0) {
        $cpName = (string)($row['cp_name'] ?? '不明');
    }

    $memo = (string)($row['memo'] ?? '');
    $memoRow = '';
    if ($memo !== '') {
        $memoRow = strtr(bank_extract_block($homeTpl, 'RECEIPT_MEMO_ROW'), [
            '{{MEMO}}' => bank_esc($memo),
        ]);
    }

    $honorific = ' 様';
    if (core_is_staff($roleRank)) {
        $honorific = '';
    }

    $vars = [
        '{{TX_ID}}'         => bank_esc((string)$row['tx_id']),
        '{{CREATED_AT}}'    => bank_esc(substr((string)$row['created_at'], 0, 19)),
        '{{CP_NAME}}'       => bank_esc($cpName),
        '{{CP_ID}}'         => bank_esc((string)$cpId),
        '{{MY_NICKNAME}}'   => $myNickname,
        '{{HONORIFIC}}'     => $honorific,
        '{{MEMO_ROW}}'      => $memoRow,
        '{{AMOUNT}}'        => bank_esc(number_format((int)$row['debit_amount'])),
        '{{CURRENCY_UNIT}}' => bank_esc($currencyUnit),
    ];
    return strtr(bank_extract_block($homeTpl, 'RECEIPT_CARD'), $vars);
}
