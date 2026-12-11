<?php

declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function system_handle_bank_settings_post(string $action, array $post): array
{
    if ($action === 'bank_leave_central') {
        core_save_settings([
            'BANK_CODE'            => '0000',
            'CENTRAL_BANK_URL'     => '',
            'CENTRAL_BANK_API_KEY' => '',
        ]);
        return ['error' => '', 'notice' => '中央銀行から脱退し、銀行コードを 0000 に戻しました（通貨の新規発行機能が復活しました）。'];
    }

    $bankCode = trim((string)($post['bank_code'] ?? ''));
    $centralUrl = trim((string)($post['central_bank_url'] ?? ''));
    $centralKey = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($post['central_bank_api_key'] ?? '')));
    $bankName = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($post['bank_name'] ?? '')));
    $subTitle = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($post['bank_subtitle'] ?? '')));
    $unit = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($post['currency_unit'] ?? '')));
    $minIdLen = (int)($post['min_login_id_len'] ?? 4);
    $minPwLen = (int)($post['min_password_len'] ?? 6);

    $enableTip = 'false';
    if (isset($post['enable_tip']) && (string)$post['enable_tip'] === '1') {
        $enableTip = 'true';
    }

    if (preg_match('/^\d{4}$/', $bankCode) !== 1) {
        return ['error' => '銀行コードは4桁の半角数字（例: 0000 や 0001）で入力してください。', 'notice' => ''];
    }
    if ($centralUrl !== '' && (mb_strlen($centralUrl, 'UTF-8') > 200 || filter_var($centralUrl, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $centralUrl))) {
        return ['error' => '中央銀行の接続先URLは http:// または https:// で始まる有効なURLを入力してください。', 'notice' => ''];
    }
    if (mb_strlen($centralKey, 'UTF-8') > 200) {
        return ['error' => '中央銀行APIキーは200文字以内で入力してください。', 'notice' => ''];
    }
    if ($bankName === '' || mb_strlen($bankName, 'UTF-8') > 40) {
        return ['error' => '銀行名は1〜40文字で入力してください。', 'notice' => ''];
    }
    if ($subTitle === '' || mb_strlen($subTitle, 'UTF-8') > 60) {
        return ['error' => 'サブタイトルは1〜60文字で入力してください。', 'notice' => ''];
    }
    if ($unit === '' || mb_strlen($unit, 'UTF-8') > 10) {
        return ['error' => '通貨単位は1〜10文字で入力してください。', 'notice' => ''];
    }
    if ($minIdLen < 1 || $minIdLen > 32 || $minPwLen < 1 || $minPwLen > 32) {
        return ['error' => 'ログインID・パスワードの最小文字数は1〜32の整数で指定してください。', 'notice' => ''];
    }

    $pairs = [
        'BANK_CODE'        => $bankCode,
        'CENTRAL_BANK_URL' => rtrim($centralUrl, '/'),
        'BANK_NAME'        => $bankName,
        'BANK_SUBTITLE'    => $subTitle,
        'CURRENCY_UNIT'    => $unit,
        'MIN_LOGIN_ID_LEN' => (string)$minIdLen,
        'MIN_PASSWORD_LEN' => (string)$minPwLen,
        'ENABLE_TIP'       => $enableTip,
    ];
    if ($centralKey !== '') {
        $pairs['CENTRAL_BANK_API_KEY'] = $centralKey;
    }
    core_save_settings($pairs);

    $msg = '銀行設定を保存しました（銀行コード：' . $bankCode . ' ／ 通貨の新規発行ボタンは自動非表示になります）。';
    if ($bankCode === '0000') {
        $msg = '銀行設定を保存しました（単独・中央銀行モード：0000）。';
    }
    return ['error' => '', 'notice' => $msg];
}
