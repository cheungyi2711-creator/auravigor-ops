<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/snapshots.php';
try {
    $db = db(); // Holds the application's shared lock while normal requests continue.
    $folder = data_dir() . '/backups';
    $lock = fopen($folder . '/backup.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('无法获取备份锁。'); }
    $name = 'ops-' . date('o-\WW') . '.sqlite';
    $file = "$folder/$name";
    if (is_file($file)) {
        check_snapshot($file);
    } else {
        write_snapshot($db, $file);
    }
    $files = glob($folder . '/ops-????-W??.sqlite') ?: [];
    rsort($files, SORT_STRING);
    foreach (array_slice($files, 4) as $old) {
        if (!unlink($old)) { throw new RuntimeException('无法轮换过期备份。'); }
    }
    foreach (glob(data_dir() . '/sessions/sess_*') ?: [] as $session) {
        if (is_file($session) && filemtime($session) < time() - 43200) { @unlink($session); }
    }
    fwrite(STDOUT, "数据库周备份已校验：$name" . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
