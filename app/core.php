<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');
umask(0077);

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function core_text(string $zh, string $en): string
{
    return function_exists('tx') ? tx($zh, $en) : $zh;
}

function aura_inside(string $path, string $directory): bool
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    $directory = rtrim(str_replace('\\', '/', $directory), '/');
    if (PHP_OS_FAMILY === 'Windows') {
        $path = strtolower($path);
        $directory = strtolower($directory);
    }
    return $path === $directory || str_starts_with($path . '/', $directory . '/');
}

function data_dir(): string
{
    static $resolved;
    if (isset($resolved)) {
        return $resolved;
    }
    $path = getenv('AURA_DATA_DIR') ?: dirname(__DIR__) . '/private';
    $path = rtrim($path, '/\\');
    $parent = realpath(dirname($path));
    if ($parent === false || in_array(basename($path), ['', '.', '..'], true)) {
        throw new RuntimeException(core_text('私有数据目录路径无效。', 'The private data directory path is invalid.'));
    }
    $candidate = realpath($path) ?: $parent . DIRECTORY_SEPARATOR . basename($path);
    foreach ([dirname(__DIR__) . '/public', dirname(__DIR__) . '/public_html', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
        if ($root !== '' && realpath($root) !== false && aura_inside($candidate, realpath($root))) {
            throw new RuntimeException(core_text('请将数据目录置于网站公开目录之外。', 'Place the data directory outside the public website directory.'));
        }
    }
    return $resolved = $candidate;
}

function aura_lock(bool $exclusive = false): void
{
    static $handle, $isExclusive;
    if (is_resource($handle)) {
        if ($exclusive && !$isExclusive) {
            throw new LogicException('数据库维护锁顺序有误。');
        }
        return;
    }
    $handle = fopen(data_dir() . '/database.lock', 'c+b');
    if ($handle === false || !flock($handle, $exclusive ? LOCK_EX : LOCK_SH)) {
        throw new RuntimeException(core_text('数据库暂时不可用。', 'The database is temporarily unavailable.'));
    }
    $isExclusive = $exclusive;
}

function aura_connection(string $path, int $flags = PDO::SQLITE_OPEN_READWRITE): PDO
{
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 6,
        PDO::SQLITE_ATTR_OPEN_FLAGS => $flags,
    ]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    return $pdo;
}

function db(): PDO
{
    static $connection;
    if (!$connection) {
        $path = data_dir() . '/operations.sqlite';
        if (!is_file($path)) {
            throw new RuntimeException(core_text('请先在服务器命令行初始化工作台。', 'Initialize the workspace from the server command line first.'));
        }
        aura_lock();
        $connection = aura_connection($path);
    }
    return $connection;
}

function boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = isset($_SERVER['HTTPS']) && !in_array(strtolower((string)$_SERVER['HTTPS']), ['', 'off', '0'], true);
    $loopback = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?$/iD', $_SERVER['HTTP_HOST'] ?? '');
    header('Cache-Control: private, no-store, no-cache, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self' data:; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
    if (!$https && !$loopback) {
        http_response_code(403);
        exit(core_text('请通过 HTTPS 打开工作台。', 'Open this workspace using HTTPS.'));
    }
    if ($https) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    if (!is_file(data_dir() . '/operations.sqlite')) {
        http_response_code(503);
        exit(core_text('请先在服务器命令行初始化工作台。', 'Initialize the workspace from the server command line first.'));
    }
    aura_lock();
    ini_set('session.use_only_cookies', '1');
    ini_set('session.save_handler', 'files');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', '1800');
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_save_path(data_dir() . '/sessions');
    session_name('auravigor_ops');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    session_cache_limiter('');
    if (!session_start()) {
        throw new RuntimeException(core_text('无法启动安全会话。', 'Unable to start a secure session.'));
    }
    if (!isset($_SESSION['admin'])) {
        return;
    }
    $now = time();
    if ($now - (int)($_SESSION['active_at'] ?? 0) >= 1800 ||
        $now - (int)($_SESSION['signed_at'] ?? 0) >= 43200 ||
        !hash_equals((string)(aura_admin()['epoch'] ?? ''), (string)($_SESSION['epoch'] ?? 'invalid'))) {
        logout();
        return;
    }
    $_SESSION['active_at'] = $now;
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_check(?string $token): void
{
    if (!isset($_SESSION['csrf']) || !is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
        throw new RuntimeException(core_text('页面已过期，请刷新后重试。', 'This page has expired. Refresh it and try again.'));
    }
}

function logged_in(): bool
{
    return isset($_SESSION['admin']) && $_SESSION['admin'] !== '';
}

function auth_username(): string
{
    return (string)($_SESSION['admin'] ?? '');
}

function aura_admin(): ?array
{
    static $admin;
    if ($admin === null) {
        $admin = db()->query('SELECT username, password_hash, epoch FROM site_admin WHERE id=1')->fetch() ?: [];
    }
    return $admin ?: null;
}

function auth_password_matches(string $password): bool
{
    $admin = aura_admin();
    return logged_in() && $admin !== null && hash_equals($admin['username'], auth_username())
        && strlen($password) <= 72 && !str_contains($password, "\0") && password_verify($password, $admin['password_hash']);
}

function aura_throttle_keys(string $scope): array
{
    return [$scope . ':all', $scope . ':' . hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'cli'))];
}

function throttle_allowed(string $scope): bool
{
    [$global, $client] = aura_throttle_keys($scope);
    $query = db()->prepare('SELECT 1 FROM auth_throttle WHERE started > ? AND ((bucket=? AND attempts>=48) OR (bucket=? AND attempts>=8)) LIMIT 1');
    $query->execute([time() - 900, $global, $client]);
    return !$query->fetchColumn();
}

function throttle_fail(string $scope): void
{
    [$global, $client] = aura_throttle_keys($scope);
    $now = time();
    $db = db();
    $record = $db->prepare('INSERT INTO auth_throttle(bucket,started,attempts) VALUES(?,?,1),(?,?,1)
        ON CONFLICT(bucket) DO UPDATE SET
        attempts=CASE WHEN started<=excluded.started-900 THEN 1 ELSE attempts+1 END,
        started=CASE WHEN started<=excluded.started-900 THEN excluded.started ELSE started END');
    $record->execute([$global, $now, $client, $now]);
    $db->prepare('DELETE FROM auth_throttle WHERE started < ?')->execute([$now - 86400]);
}

function throttle_clear(string $scope): void
{
    db()->prepare('DELETE FROM auth_throttle WHERE bucket IN (?,?)')->execute(aura_throttle_keys($scope));
}

function throttle_claim(string $scope): bool
{
    // Reserve an attempt before expensive password work, including concurrent requests.
    if (!throttle_allowed($scope)) {
        return false;
    }
    $db = db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $allowed = throttle_allowed($scope);
        if ($allowed) { throttle_fail($scope); }
        $db->exec('COMMIT');
        return $allowed;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function login(string $username, string $password): bool
{
    if (!throttle_claim('login')) {
        return false;
    }
    $admin = aura_admin();
    if ($admin === null || strlen($password) > 72 || str_contains($password, "\0") ||
        !password_verify($password, $admin['password_hash']) || !hash_equals($admin['username'], trim($username))) {
        return false;
    }
    throttle_clear('login');
    logout();
    $_SESSION = ['admin' => $admin['username'], 'epoch' => $admin['epoch'], 'signed_at' => time(), 'active_at' => time()];
    return true;
}

function logout(): void
{
    $_SESSION = [];
    if (!session_regenerate_id(true)) {
        throw new RuntimeException(core_text('无法更新会话，请重新打开页面。', 'Unable to renew your session. Reopen the page.'));
    }
}
