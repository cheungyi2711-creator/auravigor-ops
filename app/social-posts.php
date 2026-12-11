<?php
declare(strict_types=1);

function social_posts_account(): ?array
{
    records_init();
    $account = rec_unsigned($_GET['account'] ?? '');
    if ($account === 0) return null;
    $row = rec_one(
        "SELECT a.id, a.channel_id, a.name FROM op_accounts a JOIN op_channels c ON c.id=a.channel_id
         WHERE a.id=? AND c.code='social' AND a.platform IN ('instagram','facebook')",
        [$account]
    );
    if (!$row || (isset($_GET['channel']) && rec_unsigned($_GET['channel']) !== (int)$row['channel_id'])) {
        return null;
    }
    return $row;
}

function social_posts_init(): void
{
    $versionColumn="SELECT 1 FROM pragma_table_info('op_social_posts') WHERE name='ver'";
    if (rec_scalar($versionColumn)) return;
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_social_posts (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    day TEXT NOT NULL,
    post_count INTEGER NOT NULL CHECK (post_count BETWEEN 0 AND 9999999),
    ver INTEGER NOT NULL DEFAULT 1,
    PRIMARY KEY (account_id, day)
) WITHOUT ROWID
SQL);
        if (!rec_scalar($versionColumn)) $db->exec('ALTER TABLE op_social_posts ADD COLUMN ver INTEGER NOT NULL DEFAULT 1');
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function social_posts_day(mixed $value): string
{
    return rec_parse_field(['label'=>tx('日期','Date'), 'type'=>'date', 'required'=>true], $value);
}

function social_posts_post(): void
{
    $account = social_posts_account();
    if ($account === null) {
        throw new DomainException(tx('请选择 Instagram 或 Facebook。','Select Instagram or Facebook.'));
    }
    $day = social_posts_day($_GET['day'] ?? date('Y-m-d'));
    $id = (int)$account['id'];
    $action = $_POST['record_action'] ?? 'save';
    $version = rec_unsigned($_POST['ver'] ?? '');
    if (!in_array($action,['save','delete'],true)) throw new DomainException(tx('操作无效。','Invalid action.'));
    social_posts_init();
    $db = db();
    $targetDay = $day;
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($action === 'delete') {
            $change = $db->prepare('DELETE FROM op_social_posts WHERE account_id=? AND day=? AND ver=?');
            $change->execute([$id,$day,$version]);
        } else {
            $targetDay = social_posts_day($_POST['post_day'] ?? $day);
            $count = rec_parse_field(['label'=>tx('更新帖子数','Posts published'),'type'=>'count','required'=>true],$_POST['post_count'] ?? '');
            $nextVersion = random_int(2,PHP_INT_MAX);
            if (!$version || $targetDay !== $day) {
                if (rec_scalar('SELECT 1 FROM op_social_posts WHERE account_id=? AND day=?',[$id,$targetDay])) {
                    throw new DomainException(tx('该日期已有发帖记录，请从列表编辑该记录。','A post record already exists for this date. Open it from the list to edit it.'));
                }
            }
            if ($version) {
                $change = $db->prepare('UPDATE op_social_posts SET day=?,post_count=?,ver=? WHERE account_id=? AND day=? AND ver=?');
                $change->execute([$targetDay,$count,$nextVersion,$id,$day,$version]);
            } else {
                $change = $db->prepare('INSERT INTO op_social_posts (account_id,day,post_count,ver) VALUES (?,?,?,?)');
                $change->execute([$id,$targetDay,$count,$nextVersion]);
            }
        }
        if ($change->rowCount() !== 1) throw new DomainException(tx('这条记录已被修改或删除，请重新打开后再试。','This record changed or was deleted. Reopen it and try again.'));
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }

    $query = ['channel'=>$account['channel_id'], 'account'=>$account['id'], 'day'=>$targetDay, 'saved'=>$action==='delete'?'delete':'1'];
    header('Location: '.rec_url('social-posts',$query), true, 303);
    exit;
}

function social_posts_page(): void
{
    $account = social_posts_account();
    if ($account === null) {
        echo '<div class="record-empty">'.h(tx('请从社媒页面选择 Instagram 或 Facebook。','Select Instagram or Facebook from Social media.')).'</div>';
        return;
    }
    social_posts_init();
    $query = ['channel'=>$account['channel_id'], 'account'=>$account['id']];
    $today = date('Y-m-d');
    try {
        $day = social_posts_day($_GET['day'] ?? $today);
    } catch (DomainException $e) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo '<p class="alert" role="alert">'.h($e->getMessage()).'</p>';
        }
        $day = $today;
    }
    $row = rec_one('SELECT post_count,ver FROM op_social_posts WHERE account_id=? AND day=?', [$account['id'], $day]);
    if (($_GET['remove'] ?? '') === '1') {
        social_posts_confirm($query,$day,$row);
        return;
    }
    $total = (int)rec_scalar('SELECT COUNT(*) FROM op_social_posts WHERE account_id=?', [$account['id']]);
    $pages = max(1, (int)ceil($total / 25));
    $page = max(1, min($pages, rec_unsigned($_GET['pg'] ?? '')));
    $history = rec_all(
        'SELECT day,post_count FROM op_social_posts WHERE account_id=? ORDER BY day DESC LIMIT 25 OFFSET ?',
        [$account['id'], ($page - 1) * 25]
    );
    if (in_array($_GET['saved'] ?? '', ['1','delete'],true)) {
        echo '<p class="record-notice" role="status">'.h($_GET['saved']==='delete'
            ? tx('发帖记录已删除。','Post record deleted.') : tx('发帖数量已保存。','Post count saved.')).'</p>';
    }
    $editDay = $_POST['post_day'] ?? $day;
    $editCount = $_POST['post_count'] ?? $row['post_count'] ?? '';
    $version = rec_unsigned($_POST['ver'] ?? $row['ver'] ?? '');
    ?>
    <section class="record-panel">
      <div class="panel-head">
        <h2><?=h($account['name'])?> · <?=tx('每日发帖','Daily posts')?></h2>
        <?php if ($day !== $today): ?>
        <?=rec_link('social-posts',tx('返回今天','Back to today'),$query,'record-button secondary')?>
        <?php endif; ?>
      </div>
      <form class="record-filter" method="get">
        <input type="hidden" name="p" value="social-posts">
        <input type="hidden" name="channel" value="<?=h($account['channel_id'])?>">
        <input type="hidden" name="account" value="<?=h($account['id'])?>">
        <div class="field">
          <label for="social-post-day"><?=tx('查看日期','View date')?></label>
          <input id="social-post-day" name="day" type="date" required min="1900-01-01" max="2199-12-31" value="<?=h($day)?>">
        </div>
        <button class="record-button secondary" type="submit"><?=tx('查看','View')?></button>
      </form>
      <form class="record-form" method="post" action="<?=h(rec_url('social-posts',$query+['day'=>$day]))?>">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="save">
        <input type="hidden" name="ver" value="<?=h($version)?>">
        <div class="field-grid">
          <div class="field">
            <label for="social-post-record-day"><?=tx('发帖日期','Post date')?></label>
            <input id="social-post-record-day" name="post_day" type="date" required min="1900-01-01" max="2199-12-31" value="<?=h(is_string($editDay)?$editDay:$day)?>">
          </div>
          <div class="field">
            <label for="social-post-count"><?=tx('更新帖子数','Posts published')?></label>
            <input id="social-post-count" name="post_count" required type="number" min="0" max="9999999" step="1" inputmode="numeric"
                   value="<?=h(is_scalar($editCount)?$editCount:'')?>">
          </div>
        </div>
        <div class="row-actions"><button class="record-button" type="submit"><?=tx('保存','Save')?></button>
          <?php if ($row) echo rec_link('social-posts',tx('删除记录','Delete record'),$query+['day'=>$day,'remove'=>1],'record-danger'); ?>
        </div>
      </form>
    </section>
    <section class="record-panel">
      <div class="panel-head"><h2><?=tx('每日发帖记录','Daily post history')?></h2></div>
      <?php if (!$history): ?>
      <div class="record-empty"><strong><?=tx('暂无发帖记录','No post records yet')?></strong></div>
      <?php else: ?>
      <div class="record-table-wrap">
        <table class="record-table">
          <thead><tr><th scope="col"><?=tx('日期','Date')?></th><th scope="col"><?=tx('更新帖子数','Posts published')?></th><th scope="col"><?=tx('操作','Actions')?></th></tr></thead>
          <tbody>
          <?php foreach ($history as $record): ?>
          <tr>
            <td><?=h($record['day'])?></td>
            <td><?=(int)$record['post_count']?></td>
            <td><div class="row-actions"><?=rec_link('social-posts',tx('编辑','Edit'),$query+['day'=>$record['day'],'pg'=>$page])?>
              <?=rec_link('social-posts',tx('删除','Delete'),$query+['day'=>$record['day'],'pg'=>$page,'remove'=>1],'record-danger')?></div></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pages > 1): ?>
      <nav class="record-pager" aria-label="<?=tx('发帖记录分页','Post history pages')?>">
        <?php if ($page > 1) echo rec_link('social-posts',tx('上一页','Previous'),$query+['day'=>$day,'pg'=>$page-1]); ?>
        <span><?=$page?> / <?=$pages?></span>
        <?php if ($page < $pages) echo rec_link('social-posts',tx('下一页','Next'),$query+['day'=>$day,'pg'=>$page+1]); ?>
      </nav>
      <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}

function social_posts_confirm(array $query,string $day,array $row): void
{
    $query += ['day'=>$day];
    if (!$row) {
        echo '<section class="record-panel record-empty"><strong>'.h(tx('找不到这条记录。','This record could not be found.')).'</strong>'.
            rec_link('social-posts',tx('返回列表','Back to list'),$query).'</section>';
        return;
    }
    ?>
    <section class="record-panel"><h2><?=h(tx('删除发帖记录','Delete post record'))?></h2>
      <p><?=h($day.' · '.tx('更新帖子数','Posts published').' '.$row['post_count'])?></p>
      <form method="post" class="record-form">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="delete">
        <input type="hidden" name="ver" value="<?=h($row['ver'])?>">
        <div class="row-actions"><button type="submit" class="record-button danger"><?=h(tx('确认删除','Confirm delete'))?></button>
          <?=rec_link('social-posts',tx('取消','Cancel'),$query,'record-button secondary')?></div>
      </form>
    </section>
    <?php
}
