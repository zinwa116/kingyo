<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/core/ranks.php';
require_once MODULES_DIR . '/bank/ledger_helper.php';

#[\NoDiscard]
function bank_execute_transfer(PDO $pdo, int $fromId, int $toId, int $amount, string $memo, string $channelCode = 'WEB', ?string $idempotencyKey = null, string $currencyUnit = '円'): string
{
    $cleanMemo = '';
    $lockIds = [];
    $accounts = [];
    $targetId = 0;
    $fromAcc = false;
    $toAcc = false;
    $fee = 0;
    $totalOut = 0;
    $idem = '';

    if ($fromId <= 1 || $toId <= 1 || $amount <= 0 || $amount > 1000000000000) {
        return '送金先口座番号（2以上）と金額（1〜1兆）を正しく入力してください。';
    }
    if ($fromId === $toId) {
        return '自分自身の口座には送金できません。';
    }
    $cleanMemo = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $memo));
    if (mb_strlen($cleanMemo, 'UTF-8') > 100) {
        return '摘要（メモ）は100文字以内で入力してください。';
    }

    try {
        $pdo->beginTransaction();

        $lockIds = [0, $fromId, $toId];
        sort($lockIds, SORT_NUMERIC);
        $sqlLock = 'SELECT id, role_rank, status FROM accounts WHERE id = :id FOR UPDATE';
        $lockStmt = $pdo->prepare($sqlLock);
        for ($i = 0; $i < 3; $i++) {
            $targetId = $lockIds[$i];
            if (!isset($accounts[$targetId])) {
                $lockStmt->execute([':id' => $targetId]);
                $accounts[$targetId] = $lockStmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        $fromAcc = $accounts[$fromId] ?? false;
        $toAcc = $accounts[$toId] ?? false;
        if ($fromAcc === false || $fromAcc['status'] !== 'active') {
            $pdo->rollBack();
            return '送金元口座が有効ではありません。';
        }
        if ($toAcc === false || $toAcc['status'] !== 'active') {
            $pdo->rollBack();
            return '送金先の口座が存在しないか、現在利用できません。';
        }

        $fee = core_get_transfer_fee_yen((int)$fromAcc['role_rank']);
        $totalOut = $amount + $fee;

        $sqlBal = "SELECT CAST(COALESCE(SUM(credit_amount), 0) AS SIGNED) - CAST(COALESCE(SUM(debit_amount), 0) AS SIGNED) FROM ledger_entries WHERE account_id = :id AND subject_code = '2010'";
        $balStmt = $pdo->prepare($sqlBal);
        $balStmt->execute([':id' => $fromId]);
        if ((int)$balStmt->fetchColumn() < $totalOut) {
            $pdo->rollBack();
            if ($fee > 0) {
                return '残高が不足しています（送金手数料 ' . number_format($fee) . ' ' . $currencyUnit . 'が必要です）。';
            }
            return '残高が不足しています。';
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $idem = $idempotencyKey;
        } else {
            $idem = bin2hex(random_bytes(24));
        }

        bank_record_transfer_entries($pdo, $fromId, $toId, $amount, $fee, $cleanMemo, $channelCode, $idem);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            return 'この取引はすでに処理済みです（重複リクエスト）。';
        }
        return '送金処理中にシステムエラーが発生しました。';
    }

    return '';
}
