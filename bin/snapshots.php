<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/core.php';

function check_snapshot(string $file): void
{
    if (!is_file($file)) { throw new RuntimeException('找不到数据库快照。'); }
    $check = aura_connection($file, PDO::SQLITE_OPEN_READONLY);
    if ($check->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok'] ||
        $check->query('PRAGMA foreign_key_check')->fetch() !== false ||
        !$check->query('SELECT username FROM site_admin WHERE id=1')->fetch()) {
        throw new RuntimeException('数据库快照校验失败。');
    }
}

function write_snapshot(PDO $source, string $target): void
{
    $temp = tempnam(dirname($target), 'snapshot-');
    if ($temp === false) { throw new RuntimeException('无法创建临时快照文件。'); }
    try {
        $source->exec('VACUUM INTO ' . $source->quote($temp));
        check_snapshot($temp);
        if (!rename($temp, $target)) { throw new RuntimeException('无法保存校验后的快照。'); }
    } finally {
        if (is_file($temp)) { unlink($temp); }
    }
}
