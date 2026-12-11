<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/snapshots.php';
try {
    $name = $argv[1] ?? '';
    if ($argc !== 2 || !preg_match('/^(?:ops-\d{4}-W\d{2}|before-restore)\.sqlite$/D', $name)) {
        throw new RuntimeException('用法：php bin/restore.php ops-YYYY-Www.sqlite');
    }
    $dir = data_dir();
    foreach ([$dir, "$dir/sessions", "$dir/backups"] as $folder) {
        if (!is_dir($folder) && !mkdir($folder, 0700) && !is_dir($folder)) {
            throw new RuntimeException('无法创建恢复目录。');
        }
    }
    // Existing web requests finish before a replacement; new ones wait for maintenance.
    aura_lock(true);
    $source = "$dir/backups/$name";
    $live = "$dir/operations.sqlite";
    check_snapshot($source);
    $temp = tempnam($dir, 'restore-');
    if ($temp === false) { throw new RuntimeException('无法创建恢复文件。'); }
    try {
        if (!copy($source, $temp)) { throw new RuntimeException('无法复制快照。'); }
        $prepared = aura_connection($temp);
        $prepared->prepare('UPDATE site_admin SET epoch=? WHERE id=1')->execute([bin2hex(random_bytes(20))]);
        $prepared->exec('PRAGMA journal_mode=WAL');
        $prepared = null;
        check_snapshot($temp);
        if (is_file($live)) {
            $old = aura_connection($live);
            write_snapshot($old, "$dir/backups/before-restore.sqlite");
            // Convert the old DB to a single clean file; never discard a pending WAL.
            if (strtolower((string)$old->query('PRAGMA journal_mode=DELETE')->fetchColumn()) !== 'delete') {
                throw new RuntimeException('数据库正在使用，无法完成恢复。');
            }
            $old = null;
        }
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($live . $suffix)) { throw new RuntimeException('数据库尚有活动日志，恢复已中止。'); }
        }
        if (!rename($temp, $live)) { throw new RuntimeException('无法替换数据库。'); }
    } finally {
        $prepared = $old = null;
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($temp . $suffix)) { unlink($temp . $suffix); }
        }
    }
    fwrite(STDOUT, "已从 $name 恢复，请重新登录。" . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
