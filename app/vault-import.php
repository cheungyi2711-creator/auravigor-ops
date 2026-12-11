<?php
declare(strict_types=1);

require_once __DIR__.'/vault-workbook.php';

function vault_source_binding(): ?array
{
    if (PHP_SAPI!=='cli-server' || !in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)) return null;
    $binding=data_dir().'/vault-import-source.json';
    if (!is_file($binding)) return null;
    $source=json_decode((string)file_get_contents($binding),true);
    if (!is_array($source) || !is_string($source['path']??null) ||
        !is_string($source['sha256']??null) || !preg_match('/^[0-9a-f]{64}$/D',$source['sha256'])) return null;
    return $source;
}

function vault_import_matches(array $source): bool
{
    $path=$source['path'];
    return str_ends_with(strtolower($path),'.xlsx') && is_file($path) &&
        filesize($path)>0 && filesize($path)<=1000000 &&
        hash_equals($source['sha256'],(string)hash_file('sha256',$path));
}

function vault_import_page(): void
{
    $source=vault_source_binding();
    ?>
    <section class="panel">
      <h2><?=tx('导入账号表格','Import account workbook')?></h2>
      <?php if (!$source || !vault_import_matches($source)): ?>
        <p class="muted"><?=tx('没有可用的本地导入表格。','No local workbook is available to import.')?></p>
        <div class="form-actions"><a class="btn btn-secondary" href="?p=vault"><?=tx('返回密码库','Back to vault')?></a></div>
      <?php else: ?>
        <p class="muted"><?=h(basename($source['path']))?></p>
        <p><?=tx('导入后可打开每条记录，单击复制账号、密码或备注。','After importing, open a record to copy its username, password, or notes.')?></p>
        <form method="post" action="?p=vault&amp;import=1" class="form-grid">
          <?php vault_hidden_action('import'); ?>
          <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?=tx('加密导入','Import into the vault')?></button>
            <a class="btn btn-secondary" href="?p=vault"><?=tx('返回密码库','Back to vault')?></a>
          </div>
        </form>
      <?php endif; ?>
    </section>
    <?php
}

function vault_import_post(PDO $db,string $key): never
{
    $source=vault_source_binding();
    if (!$source || !vault_import_matches($source)) {
        throw new DomainException(tx('本地表格不可用或已发生变化。','The local workbook is unavailable or has changed.'));
    }
    try {
        $entries=vault_read_bound_workbook($source['path']);
    } catch (Throwable) {
        throw new DomainException(tx('无法读取已选表格，导入未写入任何记录。','The selected workbook could not be read. No records were imported.'));
    }
    if (!$entries || !vault_import_matches($source)) {
        throw new DomainException(tx('已选表格没有可用记录或已发生变化。','The selected workbook has no records or has changed.'));
    }
    $fingerprint=hash_hmac('sha256',$source['sha256'],$key);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->exec('CREATE TABLE IF NOT EXISTS vault_imports (fingerprint TEXT PRIMARY KEY) WITHOUT ROWID');
        $insert=$db->prepare('INSERT INTO vault_imports(fingerprint) VALUES (?) ON CONFLICT DO NOTHING');
        $insert->execute([$fingerprint]);
        $duplicate=$insert->rowCount()===0;
        if (!$duplicate) {
            foreach ($entries as $entry) vault_insert($db,$key,$entry);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    $message=$duplicate
        ? tx('这份表格已经导入。','This workbook has already been imported.')
        : tx('已加密导入 '.count($entries).' 条记录。','Imported '.count($entries).' encrypted records.');
    vault_redirect('',$message);
}
