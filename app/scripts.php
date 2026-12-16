<?php
declare(strict_types=1);

const SCRIPT_BODY_LIMIT = 20000;

function scripts_init(): void
{
    static $ready=false;
    if ($ready) return;
    media_library_init();
    $schema="SELECT sql FROM sqlite_master WHERE type='table' AND name='op_scripts'";
    if (str_contains((string)rec_scalar($schema),'REFERENCES op_media_products')) {
        $ready=true;
        return;
    }
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $previous=(string)rec_scalar($schema);
        $migrate=$previous!=='' && !str_contains($previous,'REFERENCES op_media_products');
        if ($migrate) $db->exec('ALTER TABLE op_scripts RENAME TO op_scripts_by_shop');
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_scripts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id INTEGER NOT NULL REFERENCES op_media_products(id),
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    request_key TEXT NOT NULL,
    ver INTEGER NOT NULL DEFAULT 1,
    UNIQUE(product_id,request_key)
);
SQL);
        if ($migrate) {
            $db->exec(<<<'SQL'
INSERT INTO op_scripts(id,product_id,title,body,updated_at,request_key,ver)
    SELECT s.id,m.id,s.title,s.body,s.updated_at,s.request_key,s.ver
    FROM op_scripts_by_shop s LEFT JOIN op_products p ON p.id=s.product_id
    LEFT JOIN op_media_products m ON m.name=trim(p.name);
-- Keep deleted script IDs reserved so old links cannot point to new content.
UPDATE sqlite_sequence SET seq=max(seq,coalesce(
    (SELECT seq FROM sqlite_sequence WHERE name='op_scripts_by_shop'),0))
    WHERE name='op_scripts';
SQL);
            if (rec_scalar('SELECT COUNT(*) FROM op_scripts_by_shop')!==rec_scalar('SELECT COUNT(*) FROM op_scripts')
                || $db->query('PRAGMA foreign_key_check(op_scripts)')->fetch()) {
                throw new RuntimeException('Scripts could not be migrated');
            }
            $db->exec('DROP TABLE op_scripts_by_shop');
        }
        $db->exec('CREATE INDEX IF NOT EXISTS op_scripts_by_product ON op_scripts(product_id,updated_at DESC,id DESC)');
        $db->exec('COMMIT');
        $ready=true;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function scripts_context(): array
{
    $mode=($_GET['mode']??null)==='new' ? 'new' : '';
    $id=0;
    foreach (['remove','edit','view'] as $entry) {
        if (!isset($_GET[$entry])) continue;
        $mode=$entry;
        $id=rec_unsigned($_GET[$entry]);
        break;
    }
    $productId=rec_unsigned($_GET['product']??'');
    $script=$id ? rec_one('SELECT * FROM op_scripts WHERE id=?',[$id]) : [];
    if ($script && !isset($_GET['product'])) $productId=(int)$script['product_id'];
    if ($script && (int)$script['product_id']!==$productId) $script=[];
    return [$mode,$productId,$script];
}

function scripts_post(): void
{
    scripts_init();
    [$mode,$productId,$script]=scripts_context();
    $action=$_POST['record_action']??null;
    $expected=['new'=>'add','edit'=>'edit','remove'=>'delete'];
    if (!isset($expected[$mode]) || $expected[$mode]!==$action ||
        !media_product_exists($productId)) {
        throw new DomainException(tx('请选择商品并打开对应的脚本表单。','Select a product and open the matching script form.'));
    }

    $db=db();
    $version=rec_unsigned($_POST['ver']??'');
    if ($action==='delete') {
        $stmt=$db->prepare('DELETE FROM op_scripts WHERE id=? AND product_id=? AND ver=?');
        $stmt->execute([$script['id']??0,$productId,$version]);
    } else {
        $title=rec_parse_field(['label'=>tx('脚本标题','Script title'),'type'=>'text','required'=>true],$_POST['title']??'');
        $body=rec_parse_field(['label'=>tx('脚本内容','Script body'),'type'=>'area','required'=>true,'max_length'=>SCRIPT_BODY_LIMIT],$_POST['body']??'');
        $now=date('Y-m-d H:i:s');
        if ($action==='edit') {
            $stmt=$db->prepare('UPDATE op_scripts SET title=?,body=?,updated_at=?,ver=ver+1 WHERE id=? AND product_id=? AND ver=?');
            $stmt->execute([$title,$body,$now,$script['id']??0,$productId,$version]);
        } else {
            $key=$_POST['request_key']??null;
            if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) {
                throw new DomainException(tx('表单已失效，请重新打开。','This form expired. Reopen it.'));
            }
            $stmt=$db->prepare('INSERT INTO op_scripts(product_id,title,body,updated_at,request_key)
                SELECT id,?,?,?,? FROM op_media_products WHERE id=? ON CONFLICT(product_id,request_key) DO NOTHING');
            $stmt->execute([$title,$body,$now,$key,$productId]);
            if ($stmt->rowCount()!==1 && !rec_scalar('SELECT 1 FROM op_scripts WHERE product_id=? AND request_key=? AND title=? AND body=?',
                [$productId,$key,$title,$body])) {
                throw new DomainException(tx('商品或脚本已变更，请重新打开。','The product or script changed. Reopen the list.'));
            }
        }
    }
    if ($action!=='add' && $stmt->rowCount()!==1) {
        throw new DomainException(tx('脚本已变更，请重新打开后再试。','This script changed. Reopen it and try again.'));
    }
    header('Location: '.rec_url('scripts',['product'=>$productId,'saved'=>$action]),true,303);
    exit;
}

function scripts_page(): void
{
    scripts_init();
    [$mode,$productId,$script]=scripts_context();
    $products=media_product_options();
    if ($mode && isset($products[$productId]) && ($mode==='new' || $script)) {
        scripts_detail($mode,$productId,$products[$productId],$script);
        return;
    }
    if ($mode) {
        echo '<p class="record-notice">'.h(tx('找不到这个脚本或商品。','This script or product could not be found.')).'</p>';
        return;
    }
    if (in_array($_GET['saved']??null,['add','edit','delete'],true)) {
        $label=($_GET['saved']==='delete') ? tx('脚本已删除。','Script deleted.') : tx('脚本已保存。','Script saved.');
        echo '<p class="record-notice" role="status">'.h($label).'</p>';
    }
    media_library_page('script-files');
    if (($_GET['product']??'')!=='' && !isset($products[$productId])) return;
    ?>
    <section class="record-panel">
        <div class="record-tools">
            <h2><?=h(tx('文字脚本','Text scripts'))?><?=isset($products[$productId])?' · '.h($products[$productId]):''?></h2>
            <?php if (isset($products[$productId])): ?>
                <?=rec_link('scripts',tx('＋ 新增脚本','+ Add script'),['product'=>$productId,'mode'=>'new'],'record-button')?>
            <?php endif; ?>
        </div>
        <?php if (isset($products[$productId])) scripts_list($productId);
        else echo '<p class="record-hint">'.h(tx('在上方「全部商品」中选择商品，即可查看或新增文字脚本。','Use the product filter above to view or write scripts.')).'</p>'; ?>
    </section>
    <?php
}

function scripts_list(int $productId): void
{
    $count=(int)rec_scalar('SELECT COUNT(*) FROM op_scripts WHERE product_id=?',[$productId]);
    $last=max(1,(int)ceil($count/25));
    $page=min($last,max(1,rec_unsigned($_GET['pg']??'')));
    $offset=($page-1)*25;
    $rows=rec_all('SELECT id,title,updated_at FROM op_scripts WHERE product_id=? ORDER BY updated_at DESC,id DESC LIMIT 25 OFFSET ?',[$productId,$offset]);
    $query=['product'=>$productId];
    if (!$rows) {
        echo '<div class="record-empty"><strong>'.h(tx('这个商品还没有脚本','This product has no scripts yet')).'</strong></div>';
        return;
    }
    ?>
    <div class="record-table-wrap"><table class="record-table">
        <thead><tr>
            <th scope="col"><?=h(tx('脚本标题','Script title'))?></th>
            <th scope="col"><?=h(tx('更新日期','Updated'))?></th>
            <th scope="col"><?=h(tx('操作','Actions'))?></th>
        </tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <th scope="row"><?=rec_link('scripts',$row['title'],$query+['view'=>$row['id']])?></th>
                <td><?=h(substr($row['updated_at'],0,10))?></td>
                <td><?=rec_link('scripts',tx('编辑','Edit'),$query+['edit'=>$row['id']])?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php if ($last>1): ?>
        <div class="record-pager">
            <?php if ($page>1) echo rec_link('scripts',tx('上一页','Previous'),$query+['pg'=>$page-1]); ?>
            <span><?=h($page.' / '.$last)?></span>
            <?php if ($page<$last) echo rec_link('scripts',tx('下一页','Next'),$query+['pg'=>$page+1]); ?>
        </div>
    <?php endif;
}

function scripts_detail(string $mode,int $productId,string $productLabel,array $script): void
{
    $query=['product'=>$productId];
    $modeQuery=$mode==='new'?['mode'=>'new']:[$mode=>$script['id']];
    $title=match ($mode) {
        'view'=>$script['title'],
        'edit'=>tx('编辑脚本','Edit script'),
        'remove'=>tx('删除脚本','Delete script'),
        default=>tx('新增脚本','Add script'),
    };
    ?>
    <section class="record-panel">
        <h2><?=h($title)?></h2>
        <p class="muted"><?=h($productLabel)?></p>
        <?php if ($mode==='view'): ?>
            <p style="white-space:pre-wrap;overflow-wrap:anywhere"><?=h($script['body'])?></p>
            <div class="row-actions" style="margin-top:16px">
                <?=rec_link('scripts',tx('编辑脚本','Edit script'),$query+['edit'=>$script['id']],'record-button')?>
                <?=rec_link('scripts',tx('返回列表','Back to list'),$query,'record-button secondary')?>
            </div>
        <?php elseif ($mode==='remove'): ?>
            <form class="record-form" method="post" action="<?=h(rec_url('scripts',$query+$modeQuery))?>">
                <?=csrf_field()?>
                <input name="record_action" type="hidden" value="delete">
                <input name="ver" type="hidden" value="<?=h($script['ver'])?>">
                <p class="record-hint"><?=h(tx('确认删除脚本「'.$script['title'].'」？','Delete the script “'.$script['title'].'”?'))?></p>
                <div class="row-actions">
                    <button class="record-button danger" type="submit"><?=h(tx('确认删除','Confirm deletion'))?></button>
                    <?=rec_link('scripts',tx('取消','Cancel'),$query+['view'=>$script['id']],'record-button secondary')?>
                </div>
            </form>
        <?php else:
            $version=rec_unsigned($_POST['ver']??$script['ver']??0);
            $key=$_POST['request_key']??null;
            if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) $key=bin2hex(random_bytes(16));
            $formTitle=is_string($_POST['title']??null)?$_POST['title']:($script['title']??'');
            $formBody=is_string($_POST['body']??null)?$_POST['body']:($script['body']??'');
            ?>
            <form class="record-form" method="post" action="<?=h(rec_url('scripts',$query+$modeQuery))?>">
                <?=csrf_field()?>
                <input name="record_action" type="hidden" value="<?=$mode==='new'?'add':'edit'?>">
                <?php if ($mode==='new'): ?>
                    <input name="request_key" type="hidden" value="<?=h($key)?>">
                <?php else: ?>
                    <input name="ver" type="hidden" value="<?=h($version)?>">
                <?php endif; ?>
                <div class="field-grid">
                    <label class="field field-wide"><?=h(tx('脚本标题','Script title'))?>
                        <input name="title" maxlength="160" value="<?=h($formTitle)?>" required>
                    </label>
                    <label class="field field-wide"><?=h(tx('脚本内容','Script body'))?>
                        <textarea name="body" rows="12" maxlength="<?=SCRIPT_BODY_LIMIT?>" required><?=h($formBody)?></textarea>
                    </label>
                </div>
                <div class="row-actions">
                    <button class="record-button" type="submit"><?=h(tx('保存','Save'))?></button>
                    <?=rec_link('scripts',tx('返回列表','Back to list'),$query,'record-button secondary')?>
                    <?php if ($mode==='edit') echo rec_link('scripts',tx('删除脚本','Delete script'),$query+['remove'=>$script['id']],'record-danger'); ?>
                </div>
            </form>
        <?php endif; ?>
    </section>
    <?php
}
