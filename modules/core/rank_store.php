<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

#[\NoDiscard]
function core_rank_default_rows(): array
{
    return [
        [-30,  'スパム',       'restricted', 0, 1, '#be123c', '#ffffff'],
        [-20,  '誤登録',       'restricted', 0, 1, '#be123c', '#ffffff'],
        [-10,  '保留',         'restricted', 0, 1, '#be123c', '#ffffff'],
        [0,    'お客',         'customer',   0, 1, '#0f766e', '#ffffff'],
        [10,   'ブロンズ',     'customer',   0, 1, '#b45309', '#ffffff'],
        [20,   'シルバー',     'customer',   0, 1, '#475569', '#ffffff'],
        [30,   'ゴールド',     'customer',   0, 1, '#d97706', '#ffffff'],
        [40,   'プラチナ',     'customer',   0, 1, '#0284c7', '#ffffff'],
        [50,   'VIP',          'customer',   0, 1, '#9333ea', '#ffffff'],
        [100,  'インターン',   'helper',     0, 1, '#1d4ed8', '#ffffff'],
        [200,  '行員',         'staff',      0, 1, '#1d4ed8', '#ffffff'],
        [300,  '主任',         'staff',      0, 1, '#1d4ed8', '#ffffff'],
        [400,  '役員',         'staff',      0, 1, '#1d4ed8', '#ffffff'],
        [1000, '頭取',         'executive',  0, 1, '#1e1b4b', '#fde047'],
    ];
}

#[\NoDiscard]
function core_rank_sqlite(): PDO
{
    static $sqlite = null;
    if ($sqlite instanceof PDO) {
        return $sqlite;
    }
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('PHP拡張 pdo_sqlite が有効ではありません。');
    }
    $path = STORAGE_DIR . '/ranks.sqlite';
    $sqlite = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $sqlite->exec('CREATE TABLE IF NOT EXISTS ranks (rank_value INTEGER PRIMARY KEY, label TEXT NOT NULL, group_name TEXT NOT NULL, fee INTEGER NOT NULL DEFAULT 0, show_badge INTEGER NOT NULL DEFAULT 1, bg_color TEXT NOT NULL DEFAULT \'#0f766e\', text_color TEXT NOT NULL DEFAULT \'#ffffff\')');
    if ((int)$sqlite->query('SELECT COUNT(*) FROM ranks')->fetchColumn() === 0) {
        $ins = $sqlite->prepare('INSERT INTO ranks (rank_value, label, group_name, fee, show_badge, bg_color, text_color) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach (core_rank_default_rows() as $row) {
            $ins->execute($row);
        }
    }
    return $sqlite;
}

#[\NoDiscard]
function core_load_ranks_from_store(bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }
    $stmt = core_rank_sqlite()->query('SELECT rank_value, label, group_name, fee, show_badge, bg_color, text_color FROM ranks ORDER BY rank_value ASC');
    $defs = [];
    foreach ($stmt->fetchAll() as $r) {
        $rv = (int)$r['rank_value'];
        $defs[$rv] = [
            'label' => (string)$r['label'],
            'group' => (string)$r['group_name'],
            'fee' => (int)$r['fee'],
            'show_badge' => (int)$r['show_badge'] === 1,
            'bg_color' => (string)$r['bg_color'],
            'text_color' => (string)$r['text_color'],
        ];
    }
    $cache = $defs;
    return $defs;
}
