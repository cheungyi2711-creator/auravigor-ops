<?php
declare(strict_types=1);

const VAULT_IDLE_SECONDS = 600;
const VAULT_SESSION_SECONDS = 28800;

function vault_db(): PDO
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS vault_config (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        salt TEXT NOT NULL,
        wrapped_key TEXT NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS vault_entries (
        id TEXT PRIMARY KEY,
        body TEXT NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        updated_at INTEGER NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS vault_entries_updated ON vault_entries(updated_at DESC, id DESC)');
    return $db;
}

function vault_config(PDO $db): ?array
{
    $row = $db->query('SELECT salt, wrapped_key FROM vault_config WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function vault_seal(string $plaintext, string $key, string $context): string
{
    $iv = random_bytes(12);
    $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $context, 16);
    if ($ciphertext === false || strlen($tag) !== 16) {
        throw new RuntimeException(tx('密码库加密失败，请稍后重试。', 'Encryption failed. Please try again.'));
    }
    return base64_encode($iv . $tag . $ciphertext);
}

function vault_open(string $envelope, string $key, string $context): string|false
{
    $raw = base64_decode($envelope, true);
    if ($raw === false || strlen($raw) <= 28 || strlen($key) !== 32) {
        return false;
    }
    return openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16), $context);
}

function vault_password_key(string $password, string $salt): string
{
    $saltBytes = base64_decode($salt, true);
    if ($saltBytes === false || strlen($saltBytes) !== 16) {
        throw new RuntimeException(tx('密码库配置读取失败。', 'The vault configuration could not be read.'));
    }
    $key = openssl_pbkdf2($password, $saltBytes, 32, 600000, 'sha256');
    if ($key === false) {
        throw new RuntimeException(tx('密码库密钥初始化失败。', 'The vault key could not be initialized.'));
    }
    return $key;
}

function vault_cookie_name(): string
{
    return 'AV_VAULT_' . substr(hash('sha256', __DIR__), 0, 12);
}

function vault_cookie(string $value, int $expires): void
{
    $params = session_get_cookie_params();
    if (!setcookie(vault_cookie_name(), $value, [
        'expires' => $expires, 'path' => $params['path'] ?: '/',
        'secure' => $params['secure'], 'httponly' => true, 'samesite' => 'Strict',
    ])) {
        throw new RuntimeException(tx('无法更新解锁状态，请重新登录。', 'Unlock status could not be updated. Please sign in again.'));
    }
}

// The session file contains a wrapped data key. Opening it also needs the browser's HttpOnly cookie.
function vault_start_session(string $key, array $config): void
{
    session_regenerate_id(true);
    $clientKey = random_bytes(32);
    $expires = time() + VAULT_SESSION_SECONDS;
    $fingerprint = hash('sha256', $config['wrapped_key']);
    $wrapped = vault_seal($key, $clientKey, 'av-session-v1:' . $fingerprint . ':' . auth_username());
    vault_cookie(bin2hex($clientKey), $expires);
    $_SESSION['av_vault'] = ['wrapped' => $wrapped, 'fingerprint' => $fingerprint, 'expires' => $expires, 'last' => time()];
}

function vault_session_key(?array $config): ?string
{
    $state = $_SESSION['av_vault'] ?? null;
    $cookie = $_COOKIE[vault_cookie_name()] ?? '';
    if (!$config || !is_array($state) || !is_string($cookie) || !preg_match('/^[a-f0-9]{64}$/D', $cookie)
        || ($state['expires'] ?? 0) <= time() || ($state['last'] ?? 0) <= time() - VAULT_IDLE_SECONDS
        || ($state['fingerprint'] ?? '') !== hash('sha256', $config['wrapped_key'])) {
        unset($_SESSION['av_vault']);
        return null;
    }
    $key = vault_open($state['wrapped'], hex2bin($cookie), 'av-session-v1:' . $state['fingerprint'] . ':' . auth_username());
    if ($key === false || strlen($key) !== 32) {
        unset($_SESSION['av_vault']);
        return null;
    }
    $_SESSION['av_vault']['last'] = time();
    return $key;
}

function vault_value(string $name, int $max, bool $required = true, bool $trim = true): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || strlen($value) > $max || str_contains($value, "\0") || !preg_match('//u', $value)) {
        throw new DomainException(tx('输入内容无效或过长，请检查后重试。', 'An entry is invalid or too long. Check your input and try again.'));
    }
    $value = $trim ? trim($value) : $value;
    if ($required && $value === '') {
        throw new DomainException(tx('请填写必填项。', 'Please complete the required fields.'));
    }
    return $value;
}

function vault_redirect(string $suffix = '', string $message = ''): never
{
    if ($message !== '') {
        $_SESSION['vault_notice'] = $message;
    }
    header('Location: ?p=vault' . $suffix, true, 303);
    exit;
}

function vault_setup_or_unlock(PDO $db, ?array $config, string $action): never
{
    if (!throttle_claim('vault')) {
        throw new DomainException(tx('尝试次数过多，请稍后再试。', 'Too many attempts. Please try again later.'));
    }
    $password = vault_value('master', 512, true, false);
    if ($action === 'setup') {
        if ($config !== null) {
            throw new DomainException(tx('密码库已经设置，请使用独立密码解锁。', 'The vault is already set up. Use its password to unlock it.'));
        }
        if (!auth_password_matches(vault_value('current', 512, true, false))) {
            throw new DomainException(tx('网站登录密码有误。', 'The website password is incorrect.'));
        }
        if (!preg_match('/^.{12,}$/usD', $password) || auth_password_matches($password)) {
            throw new DomainException(tx('独立密码至少需要 12 个字符，并且应与登录密码不同。', 'Choose a separate vault password of at least 12 characters.'));
        }
        if (!hash_equals($password, vault_value('confirm', 512, true, false))) {
            throw new DomainException(tx('两次输入的独立密码不一致。', 'The vault passwords do not match.'));
        }
        $salt = base64_encode(random_bytes(16));
        $key = random_bytes(32);
        $wrapped = vault_seal($key, vault_password_key($password, $salt), 'av-master-v1');
        $insert = $db->prepare('INSERT INTO vault_config(id,salt,wrapped_key) VALUES (1,?,?) ON CONFLICT(id) DO NOTHING');
        $insert->execute([$salt, $wrapped]);
        if ($insert->rowCount() !== 1) {
            throw new DomainException(tx('密码库已在其他窗口设置，请重新解锁。', 'The vault was set up in another window. Please unlock it.'));
        }
        $config = ['salt' => $salt, 'wrapped_key' => $wrapped];
    } else {
        if (!$config) {
            throw new DomainException(tx('请先设置密码库。', 'Set up the vault first.'));
        }
        $key = vault_open($config['wrapped_key'], vault_password_key($password, $config['salt']), 'av-master-v1');
        if ($key === false || strlen($key) !== 32) {
            throw new DomainException(tx('密码库解锁失败，请核对独立密码。', 'Unlock failed. Check your vault password.'));
        }
    }
    throttle_clear('vault');
    vault_start_session($key, $config);
    vault_redirect(($_GET['import'] ?? null) === '1' ? '&import=1' : '');
}

function vault_record(PDO $db, mixed $id): array
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        throw new DomainException(tx('凭据不存在。', 'This credential could not be found.'));
    }
    $stmt = $db->prepare('SELECT id,body,revision,updated_at FROM vault_entries WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new DomainException(tx('凭据不存在或已被删除。', 'This credential no longer exists.'));
    }
    return $row;
}

function vault_contents(array $row, string $key): array
{
    $plain = vault_open($row['body'], $key, 'av-entry-v1:' . $row['id']);
    if ($plain === false) {
        throw new RuntimeException(tx('凭据校验失败，请检查数据库备份。', 'Credential verification failed. Check your database backup.'));
    }
    return json_decode($plain, true, 8, JSON_THROW_ON_ERROR);
}

function vault_entry_category(array $data): string
{
    if (isset($data['category'])) return $data['category'];
    $title = $data['title'] ?? '';
    if (preg_match('/^(?:账号补充记录|Account reference) \d+$/uD', $title)) return '账号补充记录';
    if (preg_match('/^(?:邮箱账号|Email account)(?: #\d+)?$/uD', $title)) return '邮箱账号';
    $parts = explode(' · ', $title, 2);
    return count($parts) === 2 ? $parts[0] : '';
}

function vault_entry_body(array $payload, string $key, string $id): string
{
    return vault_seal(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $key, 'av-entry-v1:' . $id);
}

function vault_insert(PDO $db, string $key, array $payload): void
{
    $id = bin2hex(random_bytes(16));
    $stmt = $db->prepare('INSERT INTO vault_entries(id,body,updated_at) VALUES (?,?,?)');
    $stmt->execute([$id, vault_entry_body($payload, $key, $id), time()]);
}

function vault_post(): void
{
    if (!logged_in()) {
        throw new DomainException(tx('请先登录。', 'Please sign in.'));
    }
    // The front controller verifies CSRF before dispatching any POST, including every vault action.
    $action = vault_value('vault_action', 20);
    $db = vault_db();
    $config = vault_config($db);
    try {
        if ($action === 'lock') {
            unset($_SESSION['av_vault']);
            vault_cookie('', time() - 3600);
            vault_redirect();
        }
        if ($action === 'setup' || $action === 'unlock') {
            vault_setup_or_unlock($db, $config, $action);
        }
        $key = vault_session_key($config);
        if ($key === null) {
            throw new DomainException(tx('请重新解锁密码库。', 'Please unlock the vault again.'));
        }
        if ($action === 'import') {
            require_once __DIR__.'/vault-import.php';
            vault_import_post($db, $key);
        }
        if (!in_array($action, ['add', 'update', 'delete'], true)) {
            throw new DomainException(tx('未知的密码库操作。', 'Unknown vault action.'));
        }
        if ($action !== 'add') {
            $row = vault_record($db, $_POST['id'] ?? null);
            $id = $row['id'];
            $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($revision !== (int)$row['revision']) {
                throw new DomainException(tx('这条凭据已在其他窗口修改，请重新打开。', 'This credential was edited in another window. Reopen it to continue.'));
            }
        }
        if ($action === 'delete') {
            $stmt = $db->prepare('DELETE FROM vault_entries WHERE id = ? AND revision = ?');
            $stmt->execute([$id, $revision]);
            if ($stmt->rowCount() !== 1) {
                throw new DomainException(tx('凭据已经变更，请重新查看。', 'The credential has changed. Please reopen it.'));
            }
            vault_redirect('', tx('凭据已删除。', 'Credential deleted.'));
        }
        $previous = $action === 'update' ? vault_contents($row, $key) : [];
        $payload = [
            'title' => vault_value('title', 512), 'login' => vault_value('login_name', 2048, false),
            'password' => vault_value('secret', 4096, $action === 'add', false),
            'url' => vault_value('url', 4096, false), 'note' => vault_value('note', 32768, false),
            'category' => isset($_POST['category']) ? vault_value('category', 256, false) : vault_entry_category($previous),
        ];
        if ($action === 'update' && $payload['password'] === '') {
            $payload['password'] = $previous['password'];
        }
        if ($action === 'add') {
            vault_insert($db, $key, $payload);
        } else {
            $body = vault_entry_body($payload, $key, $id);
            $stmt = $db->prepare('UPDATE vault_entries SET body=?,updated_at=?,revision=revision+1 WHERE id=? AND revision=?');
            $stmt->execute([$body, time(), $id, $revision]);
            if ($stmt->rowCount() !== 1) {
                throw new DomainException(tx('凭据已经变更，请重新查看。', 'The credential has changed. Please reopen it.'));
            }
        }
        vault_redirect('', tx('凭据已保存。', 'Credential saved.'));
    } catch (DomainException $error) {
        $suffix = $action === 'import' || ($_GET['import'] ?? null) === '1' ? '&import=1' : '';
        vault_redirect($suffix, $error->getMessage());
    }
}

function vault_hidden_action(string $action): void
{
    echo csrf_field(), '<input type="hidden" name="vault_action" value="', h($action), '">';
}

function vault_gate(bool $exists, bool $resumeImport): void
{
    ?>
    <section class="panel vault-gate">
        <h2><?= $exists ? tx('解锁密码库', 'Unlock vault') : tx('设置独立密码', 'Set a vault password') ?></h2>
        <p class="muted"><?= $exists ? tx('输入独立密码，查看保存的账号和密码。', 'Enter your vault password to see saved credentials.') : tx('独立密码用于加密所有凭据。请妥善保存，恢复数据库备份时也需要它。', 'Your vault password encrypts all credentials. Keep a copy in a safe place. You will also need it after restoring a backup.') ?></p>
        <form method="post" action="?p=vault<?= $resumeImport ? '&amp;import=1' : '' ?>" class="form-grid">
            <?php vault_hidden_action($exists ? 'unlock' : 'setup'); ?>
            <?php if (!$exists): ?>
                <label class="field"><?= tx('网站登录密码', 'Website login password') ?><input type="password" name="current" autocomplete="current-password" required></label>
            <?php endif; ?>
            <label class="field"><?= $exists ? tx('密码库独立密码', 'Vault password') : tx('新独立密码（至少 12 个字符）', 'New vault password (at least 12 characters)') ?>
                <input type="password" name="master" autocomplete="<?= $exists ? 'current-password' : 'new-password' ?>" required <?= $exists ? '' : 'minlength="12"' ?>>
            </label>
            <?php if (!$exists): ?>
                <label class="field"><?= tx('再次输入独立密码', 'Confirm vault password') ?><input type="password" name="confirm" autocomplete="new-password" minlength="12" required></label>
            <?php endif; ?>
            <div class="form-actions"><button class="btn btn-primary" type="submit"><?= $exists ? tx('解锁密码库', 'Unlock vault') : tx('创建并解锁', 'Create and unlock') ?></button></div>
        </form>
    </section>
    <?php
}

function vault_editor(?array $row, ?array $data): void
{
    ?>
    <section class="panel">
        <h2><?= $row ? tx('编辑凭据', 'Edit credential') : tx('添加凭据', 'Add credential') ?></h2>
        <form method="post" action="?p=vault" autocomplete="off" class="form-grid">
            <?php vault_hidden_action($row ? 'update' : 'add'); ?>
            <?php if ($row): ?>
                <input type="hidden" name="id" value="<?= h($row['id']) ?>">
                <input type="hidden" name="revision" value="<?= h($row['revision']) ?>">
            <?php endif; ?>
            <label class="field"><?= tx('名称', 'Name') ?><input name="title" maxlength="128" value="<?= h($data['title'] ?? '') ?>" required placeholder="<?= tx('例如 TikTok 店铺后台', 'e.g. TikTok Seller Center') ?>"></label>
            <label class="field"><?= tx('分类', 'Category') ?><input name="category" maxlength="64" value="<?= h(vault_entry_category($data ?? [])) ?>"></label>
            <label class="field"><?= tx('账号或邮箱', 'Username or email') ?><input name="login_name" maxlength="512" value="<?= h($data['login'] ?? '') ?>" autocomplete="off" spellcheck="false"></label>
            <label class="field"><?= $row ? tx('新密码（留空保留现有密码）', 'New password (leave blank to keep the current one)') : tx('密码', 'Password') ?>
                <input type="password" name="secret" maxlength="1024" autocomplete="new-password" <?= $row ? '' : 'required' ?>>
            </label>
            <label class="field"><?= tx('登录网址', 'Login URL') ?><input name="url" maxlength="1024" value="<?= h($data['url'] ?? '') ?>" spellcheck="false" placeholder="https://"></label>
            <label class="field"><?= tx('备注', 'Notes') ?><textarea name="note" maxlength="8192" rows="3"><?= h($data['note'] ?? '') ?></textarea></label>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><?= tx('保存凭据', 'Save credential') ?></button> <a class="btn btn-secondary" href="?p=vault"><?= tx('取消', 'Cancel') ?></a></div>
        </form>
    </section>
    <?php
}

function vault_details(array $row, array $data, bool $confirmDelete): void
{
    $id = h($row['id']);
    ?>
    <section class="panel">
        <h2><?= $confirmDelete ? tx('确认删除凭据', 'Delete credential') : h($data['title']) ?></h2>
        <?php if ($confirmDelete): ?>
            <p><?= h(sprintf(tx('确定删除「%s」吗？', 'Delete “%s”?'), $data['title'])) ?></p>
            <form action="?p=vault" method="post" class="form-actions">
                <?php vault_hidden_action('delete'); ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="revision" value="<?= h($row['revision']) ?>">
                <button type="submit" class="btn btn-danger"><?= tx('确认删除', 'Confirm deletion') ?></button> <a href="?p=vault" class="btn btn-secondary"><?= tx('取消', 'Cancel') ?></a>
            </form>
        <?php else: ?>
            <div data-vault-copy
                 data-copied="<?= h(tx('已复制到剪贴板。', 'Copied to clipboard.')) ?>"
                 data-copy-failed="<?= h(tx('无法访问剪贴板，请选中文字后手动复制。', 'Clipboard access failed. Select the value and copy it manually.')) ?>">
                <dl class="vault-details">
                    <?php vault_copy_field(tx('账号或邮箱', 'Username or email'), $data['login'], tx('复制账号', 'Copy username')); ?>
                    <?php vault_copy_field(tx('密码', 'Password'), $data['password'], tx('复制密码', 'Copy password')); ?>
                    <?php vault_copy_field(tx('登录网址', 'Login URL'), $data['url'], tx('复制网址', 'Copy URL')); ?>
                    <?php vault_copy_field(tx('备注', 'Notes'), $data['note'], tx('复制备注', 'Copy notes')); ?>
                </dl>
                <p class="notice" data-copy-status role="status" hidden></p>
            </div>
            <script src="vault-copy.js?v=1" defer></script>
            <div class="form-actions"><a href="?p=vault&amp;edit=<?= $id ?>" class="btn btn-secondary"><?= tx('编辑', 'Edit') ?></a>
                <a href="?p=vault&amp;remove=<?= $id ?>" class="btn btn-secondary"><?= tx('删除', 'Delete') ?></a> <a href="?p=vault"><?= tx('返回列表', 'Back to list') ?></a></div>
        <?php endif; ?>
    </section>
    <?php
}

function vault_copy_field(string $label, string $value, string $copyLabel): void
{
    ?>
    <dt><?= h($label) ?></dt>
    <?php if ($value === ''): ?>
        <dd>—</dd>
    <?php else: ?>
        <dd><div class="row-actions"><code dir="auto" data-copy-value><?= str_replace("\r", '&#13;', h($value)) ?></code>
            <button class="btn btn-secondary" type="button" data-copy-field><?= h($copyLabel) ?></button></div></dd>
    <?php endif; ?>
    <?php
}

function vault_list(PDO $db, string $key): void
{
    $groups = [];
    $total = 0;
    foreach ($db->query('SELECT id,body,updated_at FROM vault_entries ORDER BY updated_at DESC,id DESC') as $row) {
        $data = vault_contents($row, $key);
        $category = vault_entry_category($data);
        $prefix = $category . ' · ';
        $title = $category !== '' && str_starts_with($data['title'], $prefix) ? substr($data['title'], strlen($prefix)) : $data['title'];
        $groups[$category][] = ['id'=>$row['id'], 'title'=>$title, 'updated_at'=>$row['updated_at']];
        ++$total;
    }
    ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
    ?>
    <section class="panel">
        <div class="panel-head">
            <h2><?= tx('账号凭据', 'Credentials') ?> <small><?= $total ?></small></h2>
            <div class="row-actions">
                <?php if (PHP_SAPI==='cli-server' && is_file(data_dir().'/vault-import-source.json')): ?>
                    <a class="btn btn-secondary" href="?p=vault&amp;import=1"><?= tx('导入表格', 'Import spreadsheet') ?></a>
                <?php endif; ?>
                <a class="btn btn-primary" href="?p=vault&amp;add=1"><?= tx('添加凭据', 'Add credential') ?></a>
            </div>
        </div>
        <?php if ($total === 0): ?>
            <p class="muted"><?= tx('还没有保存账号，点击「添加凭据」录入第一条。', 'No credentials yet. Select “Add credential” to save your first account.') ?></p>
        <?php else: ?>
            <div class="vault-categories">
                <?php foreach ($groups as $category => $entries): ?>
                    <details class="vault-category">
                        <summary><?= h($category === '' ? tx('未分类', 'Uncategorized') : (string)$category) ?> <span class="record-chip"><?= count($entries) ?></span></summary>
                        <div class="table-wrap"><table><thead><tr><th scope="col"><?= tx('名称', 'Name') ?></th><th scope="col"><?= tx('更新日期', 'Last updated') ?></th><th scope="col"><?= tx('操作', 'Actions') ?></th></tr></thead><tbody>
                            <?php foreach ($entries as $entry): ?>
                                <tr><td><?= h($entry['title']) ?></td><td><?= h(date('Y-m-d', (int)$entry['updated_at'])) ?></td>
                                    <td><a href="?p=vault&amp;view=<?= h($entry['id']) ?>"><?= tx('查看凭据', 'View credential') ?></a></td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php
}

function vault_page(): void
{
    if (!logged_in()) {
        throw new DomainException(tx('请先登录。', 'Please sign in.'));
    }
    if (isset($_SESSION['vault_notice'])) {
        echo '<p class="notice" role="status">', h($_SESSION['vault_notice']), '</p>';
        unset($_SESSION['vault_notice']);
    }
    $db = vault_db();
    $config = vault_config($db);
    $key = vault_session_key($config);
    $import = ($_GET['import'] ?? null) === '1';
    if ($key === null) {
        vault_gate($config !== null, $import);
        return;
    }
    $timeout = max(1, min(VAULT_IDLE_SECONDS, $_SESSION['av_vault']['expires'] - time()));
    ?>
    <section data-vault-open data-vault-timeout="<?= $timeout ?>">
        <div class="panel-head"><p class="muted"><?= tx('密码库已解锁，10 分钟无操作后自动上锁。', 'The vault locks after 10 minutes of inactivity.') ?></p>
            <form method="post" action="?p=vault"><?php vault_hidden_action('lock'); ?><button type="submit" class="btn btn-secondary"><?= tx('立即上锁', 'Lock now') ?></button></form>
        </div>
    <?php
    try {
        if ($import) {
            require_once __DIR__.'/vault-import.php';
            vault_import_page();
        } elseif (isset($_GET['add'])) {
            vault_editor(null, null);
        } elseif (isset($_GET['edit']) || isset($_GET['view']) || isset($_GET['remove'])) {
            $row = vault_record($db, $_GET['edit'] ?? $_GET['view'] ?? $_GET['remove']);
            $data = vault_contents($row, $key);
            if (isset($_GET['edit'])) {
                vault_editor($row, $data);
            } else {
                vault_details($row, $data, isset($_GET['remove']));
            }
        } else {
            vault_list($db, $key);
        }
    } catch (DomainException $error) {
        echo '<p role="alert" class="notice">', h($error->getMessage()), ' <a href="?p=vault">', tx('返回密码库', 'Return to vault'), '</a></p>';
    }
    echo '</section>';
}
