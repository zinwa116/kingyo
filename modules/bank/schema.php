<?php
declare(strict_types=1);

if (!defined('MODULES_DIR')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once MODULES_DIR . '/bootstrap/ddl.php';

function bank_ensure_schema(PDO $pdo): void
{
    static $checked = false;
    $sql = "SHOW TABLES LIKE 'ledger_entries'";
    $stmt = false;
    $created = false;

    if ($checked === true) {
        return;
    }

    $stmt = $pdo->query($sql);
    if ($stmt !== false && $stmt->fetchColumn() !== false) {
        $checked = true;
        return;
    }

    $created = bootstrap_create_tables($pdo);
    if ($created !== true) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Failed to ensure banking ledger schema.');
    }
    $checked = true;
}
