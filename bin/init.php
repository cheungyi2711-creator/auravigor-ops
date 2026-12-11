<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/core.php';

try {
    $username = trim($argv[1] ?? '');
    if ($argc !== 2 || !preg_match('/^[^\p{C}]{1,64}$/uD', $username)) {
        throw new RuntimeException('用法：php bin/init.php 用户名。密码由标准输入或 AURA_INIT_PASSWORD 提供。');
    }
    $dir = data_dir();
    foreach ([$dir, "$dir/sessions", "$dir/backups"] as $folder) {
        if (!is_dir($folder) && !mkdir($folder, 0700) && !is_dir($folder)) {
            throw new RuntimeException('无法创建私有数据目录。');
        }
    }
    aura_lock(true);
    $live = "$dir/operations.sqlite";
    if (file_exists($live)) {
        throw new RuntimeException('工作台已初始化。现有数据库保持原样。');
    }
    $password = getenv('AURA_INIT_PASSWORD');
    if ($password === false) {
        $interactive = stream_isatty(STDIN);
        $hidden = false;
        if ($interactive) {
            if (PHP_OS_FAMILY !== 'Windows' && function_exists('exec')) {
                exec('stty -echo', $unused, $status);
                $hidden = $status === 0;
            }
            if (!$hidden) {
                throw new RuntimeException('当前终端不支持隐藏输入。请通过标准输入管道或 AURA_INIT_PASSWORD 提供密码。');
            }
            fwrite(STDERR, '请输入登录密码：');
        }
        try {
            $password = rtrim((string)fgets(STDIN), "\r\n");
        } finally {
            if ($hidden) { exec('stty echo'); fwrite(STDERR, PHP_EOL); }
        }
    }
    if (!preg_match('/^.{12,}$/usD', $password) || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new RuntimeException('登录密码至少 12 个字符，最多 72 个 UTF-8 字节。');
    }
    $temp = tempnam($dir, 'init-');
    if ($temp === false) { throw new RuntimeException('无法创建数据库。'); }
    try {
        $db = aura_connection($temp, PDO::SQLITE_OPEN_READWRITE | PDO::SQLITE_OPEN_CREATE);
        $db->beginTransaction();
        $db->exec('CREATE TABLE site_admin(id INTEGER PRIMARY KEY CHECK(id=1), username TEXT NOT NULL, password_hash TEXT NOT NULL, epoch TEXT NOT NULL)');
        $db->exec('CREATE TABLE auth_throttle(bucket TEXT PRIMARY KEY, started INTEGER NOT NULL, attempts INTEGER NOT NULL) WITHOUT ROWID');
        $db->prepare('INSERT INTO site_admin(id,username,password_hash,epoch) VALUES(1,?,?,?)')
           ->execute([$username, password_hash($password, PASSWORD_DEFAULT), bin2hex(random_bytes(20))]);
        $db->commit();
        unset($password);
        if (strtolower((string)$db->query('PRAGMA journal_mode=WAL')->fetchColumn()) !== 'wal') {
            throw new RuntimeException('请使用支持 SQLite WAL 的本地磁盘。');
        }
        $db = null;
        if (!rename($temp, $live)) { throw new RuntimeException('无法保存数据库。'); }
    } finally {
        $db = null;
        if (is_file($temp)) { unlink($temp); }
    }
    fwrite(STDOUT, "已建立工作台账号 $username" . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
