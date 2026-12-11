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
    if (!rec_scalar("SELECT 1 FROM sqlite_master WHERE type='table' AND name='op_social_posts'")) {
        db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_social_posts (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    day TEXT NOT NULL,
    post_count INTEGER NOT NULL CHECK (post_count BETWEEN 0 AND 9999999),
    PRIMARY KEY (account_id, day)
) WITHOUT ROWID
SQL);
    }
}

function social_posts_day(): string
{
    return rec_parse_field(
        ['label'=>tx('日期','Date'), 'type'=>'date', 'required'=>true],
        $_GET['day'] ?? date('Y-m-d')
    );
}

function social_posts_post(): void
{
    $account = social_posts_account();
    if ($account === null) {
        throw new DomainException(tx('请选择 Instagram 或 Facebook。','Select Instagram or Facebook.'));
    }
    $day = social_posts_day();
    $count = rec_parse_field(
        ['label'=>tx('更新帖子数','Posts published'), 'type'=>'count', 'required'=>true],
        $_POST['post_count'] ?? ''
    );
    social_posts_init();
    db()->prepare(
        'INSERT INTO op_social_posts (account_id,day,post_count) VALUES (?,?,?)
         ON CONFLICT(account_id,day) DO UPDATE SET post_count=excluded.post_count'
    )->execute([$account['id'], $day, $count]);

    $query = ['channel'=>$account['channel_id'], 'account'=>$account['id'], 'day'=>$day, 'saved'=>1];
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
        $day = social_posts_day();
    } catch (DomainException $e) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo '<p class="alert" role="alert">'.h($e->getMessage()).'</p>';
        }
        $day = $today;
    }
    $count = rec_scalar('SELECT post_count FROM op_social_posts WHERE account_id=? AND day=?', [$account['id'], $day]);
    $total = (int)rec_scalar('SELECT COUNT(*) FROM op_social_posts WHERE account_id=?', [$account['id']]);
    $pages = max(1, (int)ceil($total / 25));
    $page = max(1, min($pages, rec_unsigned($_GET['pg'] ?? '')));
    $history = rec_all(
        'SELECT day,post_count FROM op_social_posts WHERE account_id=? ORDER BY day DESC LIMIT 25 OFFSET ?',
        [$account['id'], ($page - 1) * 25]
    );
    $hasRecord = $count !== false;
    if (($_GET['saved'] ?? '') === '1') {
        echo '<p class="record-notice" role="status">'.h(tx('发帖数量已保存。','Post count saved.')).'</p>';
    }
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
        <div class="field-grid">
          <div class="field">
            <label for="social-post-count"><?=h($day)?> · <?=$day===$today?tx('今日更新帖子数','Posts published today'):tx('更新帖子数','Posts published')?></label>
            <input id="social-post-count" name="post_count" required type="number" min="0" max="9999999" step="1" inputmode="numeric"
                   value="<?=$hasRecord?(int)$count:''?>">
          </div>
        </div>
        <div class="row-actions"><button class="record-button" type="submit"><?=tx('保存','Save')?></button></div>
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
            <td><?=rec_link('social-posts',tx('编辑','Edit'),$query+['day'=>$record['day'],'pg'=>$page])?></td>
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
