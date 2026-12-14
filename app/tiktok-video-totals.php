<?php
declare(strict_types=1);

function tiktok_video_totals_init(): void
{
    records_init();
    if ((int)rec_scalar("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('op_tiktok_weekly_video_totals','op_tiktok_video_publications')")===2) return;
    db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_tiktok_weekly_video_totals (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    week_start TEXT NOT NULL,
    recovered_videos INTEGER CHECK(recovered_videos IS NULL OR (typeof(recovered_videos)='integer' AND recovered_videos>=0)),
    owned_videos_published INTEGER CHECK(owned_videos_published IS NULL OR (typeof(owned_videos_published)='integer' AND owned_videos_published>=0)),
    ver INTEGER NOT NULL,
    PRIMARY KEY(account_id,week_start)
) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS op_tiktok_video_publications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    handle TEXT NOT NULL,
    published_day TEXT NOT NULL,
    published_time TEXT,
    product_id INTEGER NOT NULL REFERENCES op_products(id),
    units INTEGER NOT NULL DEFAULT 1 CHECK(typeof(units)='integer' AND units>0),
    request_key TEXT NOT NULL,
    deleted INTEGER NOT NULL DEFAULT 0 CHECK(deleted IN (0,1)),
    ver INTEGER NOT NULL,
    UNIQUE(account_id,request_key)
);
CREATE INDEX IF NOT EXISTS op_tiktok_video_publications_day ON op_tiktok_video_publications(account_id,published_day);
SQL);
}

function tiktok_video_totals_find(int $accountId,string $week): array
{
    tiktok_video_totals_init();
    return rec_one('SELECT * FROM op_tiktok_weekly_video_totals WHERE account_id=? AND week_start=?',[$accountId,$week]);
}

function tiktok_video_totals_save(int $accountId,string $week,int $version,?int $creators,?int $owned): void
{
    if ($creators===null && $owned===null) {
        throw new DomainException(tx('请至少填写一项视频数量，可以填 0。','Enter at least one video count. Zero is allowed.'));
    }
    if (($creators!==null && $creators<0) || ($owned!==null && $owned<0) || rec_plan_start('week',$week)!==$week ||
        !rec_scalar("SELECT 1 FROM op_accounts a JOIN op_channels c ON c.id=a.channel_id WHERE a.id=? AND a.kind='shop' AND c.code='tiktok'",[$accountId])) {
        throw new DomainException(tx('店铺、日期或视频数量无效。','Invalid store, week, or video count.'));
    }
    $row=tiktok_video_totals_find($accountId,$week);
    if ((int)($row['ver']??0)!==$version) throw new DomainException(tx('视频周合计已变更，请重新打开后再保存。','Weekly video totals changed. Reopen the record before saving.'));
    db()->prepare('INSERT INTO op_tiktok_weekly_video_totals(account_id,week_start,recovered_videos,owned_videos_published,ver)
        VALUES(?,?,?,?,?) ON CONFLICT(account_id,week_start) DO UPDATE SET recovered_videos=excluded.recovered_videos,
        owned_videos_published=excluded.owned_videos_published,ver=excluded.ver')
        ->execute([$accountId,$week,$creators,$owned,random_int(1,PHP_INT_MAX)]);
}

// Count each publication once on its own date, regardless of sample count.
function tiktok_video_creator_details(int $accountId,array $bounds): array
{
    require_once __DIR__.'/creator-work.php';
    creator_init();
    $details=rec_all('SELECT day,SUM(videos) AS videos,MAX(from_contact) AS from_contact FROM (
            SELECT recovered_day AS day,videos,contact_handle IS NOT NULL AS from_contact
            FROM op_creator_publications
            WHERE account_id=:account AND recovered_day>=:first AND recovered_day<:until
            UNION ALL SELECT day,videos,0 FROM op_outreach
            WHERE account_id=:account AND day>=:first AND day<:until
            UNION ALL SELECT published_day,units,0 FROM op_tiktok_video_publications
            WHERE account_id=:account AND published_day>=:first AND published_day<:until AND deleted=0
        ) GROUP BY day',['account'=>$accountId,'first'=>$bounds[0],'until'=>$bounds[1]]);
    return array_column($details,null,'day');
}

// Keep the original daily inputs editable. Only adjust the displayed rows.
function tiktok_video_effective_daily_rows(array $rows,?int $accountId=null,string $field='recovered_videos'): array
{
    if (!$rows) return [];
    $days=array_column($rows,'day');
    $bounds=[min($days),(new DateTimeImmutable(max($days)))->modify('+1 day')->format('Y-m-d')];
    $byAccount=[];
    foreach ($rows as &$row) {
        $shop=$accountId??(int)$row['account_id'];
        $byAccount[$shop]??=tiktok_video_creator_details($shop,$bounds);
        $detail=$byAccount[$shop][$row['day']]??null;
        if ($detail && $detail['from_contact']) $row[$field]=max((int)$row[$field],(int)$detail['videos']);
    }
    unset($row);
    return $rows;
}

function tiktok_video_period_total(int $accountId,string $metric,array $bounds): ?int
{
    if (!in_array($metric,['recovered_videos','owned_videos_published'],true)) throw new LogicException('Invalid video metric');
    $daily=rec_all("SELECT day,$metric AS value FROM op_tiktok_daily_records
        WHERE account_id=? AND day>=? AND day<? AND $metric IS NOT NULL",[$accountId,...$bounds]);
    $savedDays=array_column($daily,'value','day');
    $days=$savedDays;
    $details=[];
    if ($metric==='recovered_videos') {
        $details=tiktok_video_creator_details($accountId,$bounds);
        foreach ($details as $day=>$row) {
            if (!isset($savedDays[$day]) || $row['from_contact']) {
                $days[$day]=max((int)($savedDays[$day]??0),(int)$row['videos']);
            }
        }
    }
    $total=$metric==='recovered_videos' || $days ? array_sum($days) : null;
    $weeks=rec_all("SELECT week_start,date(week_start,'+7 days') AS end_day,$metric AS value
        FROM op_tiktok_weekly_video_totals WHERE account_id=? AND week_start<? AND date(week_start,'+7 days')>? AND $metric IS NOT NULL",
        [$accountId,$bounds[1],$bounds[0]]);
    foreach ($weeks as $week) {
        if ($week['week_start']<$bounds[0] || $week['end_day']>$bounds[1]) {
            for ($day=max($week['week_start'],$bounds[0]);$day<min($week['end_day'],$bounds[1]);$day=(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')) {
                if (!array_key_exists($day,$savedDays)) return null;
            }
            continue;
        }
        $dailyTotal=0;
        $hasContact=false;
        foreach ($days as $day=>$value) {
            if ($day<$week['week_start'] || $day>=$week['end_day']) continue;
            $dailyTotal+=(int)$value;
            if (!empty($details[$day]['from_contact'])) $hasContact=true;
        }
        $weekTotal=(int)$week['value'];
        if ($hasContact) $weekTotal=max($weekTotal,$dailyTotal);
        $total=($total??0)-$dailyTotal+$weekTotal;
    }
    return $total;
}

function tiktok_video_totals_form(array $scope,string $week): void
{
    $row=tiktok_video_totals_find($scope['account'],$week);
    $posted=($_POST['record_action']??'')==='video-totals';
    $version=$posted ? ($_POST['video_ver']??'') : ($row['ver']??0);
    ?>
    <section class="record-panel">
      <h2><?=tx('视频发布周合计','Weekly video publishing totals')?></h2>
      <p class="record-hint"><?=tx('只有整周数量时在这里补录，留空则按每日记录和达人明细汇总。若本周有建联达人发布视频，周报取达人周合计与逐日统计中的较大值。跨月时需补每日数量才能按月拆分。',
          'Enter whole-week totals here or leave blank to use daily counts and details. For weeks with videos from logged contacts, the higher of the weekly and summed daily creator counts applies. Weeks crossing months need daily counts for a monthly split.')?></p>
      <?php if (($_GET['saved']??'')==='videos'): ?><p class="record-notice" role="status"><?=tx('视频周合计已保存。','Weekly video totals saved.')?></p><?php endif; ?>
      <form method="post" class="record-form" action="<?=h(rec_url('ad-spend',$scope+['date'=>$week]))?>">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="video-totals">
        <input type="hidden" name="week_start" value="<?=h($week)?>">
        <input type="hidden" name="video_ver" value="<?=h(is_scalar($version)?$version:'')?>">
        <div class="field-grid">
          <?php foreach (['recovered_videos'=>tx('达人发布视频（条）','Creator videos published'),'owned_videos_published'=>tx('自营视频发布（条）','In-house videos published')] as $field=>$label):
              $value=$posted ? ($_POST[$field]??'') : ($row[$field]??''); ?>
            <label class="field"><?=h($label)?><input type="number" min="0" max="9999999" step="1" name="<?=h($field)?>" value="<?=h(is_scalar($value)?$value:'')?>"></label>
          <?php endforeach; ?>
        </div>
        <div class="row-actions"><button class="record-button" type="submit"><?=tx('保存视频合计','Save video totals')?></button></div>
      </form>
    </section>
    <?php
    tiktok_video_publications_form($scope,$week);
}

function tiktok_video_publication_save(int $accountId,string $week): void
{
    $id=rec_unsigned($_POST['publication_id']??'');
    $version=rec_unsigned($_POST['publication_ver']??'');
    $old=$id ? rec_one('SELECT * FROM op_tiktok_video_publications WHERE id=? AND account_id=? AND deleted=0',[$id,$accountId]) : [];
    if ($id && (!$old || (int)$old['ver']!==$version)) throw new DomainException(tx('视频记录已变更，请重新打开。','The video record changed. Reopen it.'));
    $end=(new DateTimeImmutable($week))->modify('+7 days')->format('Y-m-d');
    if ($old && ($old['published_day']<$week || $old['published_day']>=$end)) throw new DomainException(tx('请选择这周的视频记录。','Select a video record from this week.'));
    if (($_POST['record_action']??'')==='publication-delete') {
        if (!$old) throw new DomainException(tx('视频记录已不存在。','This video record no longer exists.'));
        db()->prepare('UPDATE op_tiktok_video_publications SET deleted=1,ver=? WHERE id=? AND account_id=?')->execute([random_int(1,PHP_INT_MAX),$id,$accountId]);
        return;
    }
    $handle=rec_parse_field(['label'=>tx('达人用户名','Creator username'),'type'=>'text','required'=>true],$_POST['handle']??'');
    $handle=ltrim($handle,'@');
    if (!preg_match('/^[A-Za-z0-9._]{1,64}$/D',$handle)) throw new DomainException(tx('达人用户名无效。','Invalid creator username.'));
    $day=rec_parse_field(['label'=>tx('发布日期','Publication date'),'type'=>'date','required'=>true],$_POST['published_day']??'');
    if ($day<$week || $day>=$end) throw new DomainException(tx('请选择所选周内的发布日期。','Choose a publication date within the selected week.'));
    $time=$_POST['published_time']??'';
    if (!is_string($time) || ($time!=='' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time))) throw new DomainException(tx('发布时间无效。','Invalid publication time.'));
    $product=rec_unsigned($_POST['publication_product']??'');
    if (!rec_scalar('SELECT 1 FROM op_products WHERE id=? AND account_id=?',[$product,$accountId])) throw new DomainException(tx('请选择当前店铺的寄样商品。','Choose a sample product from this store.'));
    $units=rec_parse_field(['label'=>tx('发布数量','Videos published'),'type'=>'positive','required'=>true],$_POST['publication_units']??'1');
    $values=[$handle,$day,$time!==''?$time:null,$product,$units,random_int(1,PHP_INT_MAX)];
    if ($old) {
        db()->prepare('UPDATE op_tiktok_video_publications SET handle=?,published_day=?,published_time=?,product_id=?,units=?,ver=? WHERE id=? AND account_id=?')
            ->execute([...$values,$id,$accountId]);
    } else {
        $key=$_POST['publication_key']??'';
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) throw new DomainException(tx('请重新打开上传记录表单。','Reopen the publication form.'));
        db()->prepare('INSERT INTO op_tiktok_video_publications(handle,published_day,published_time,product_id,units,ver,account_id,request_key)
            VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(account_id,request_key) DO NOTHING')->execute([...$values,$accountId,$key]);
    }
}

function tiktok_video_publications_form(array $scope,string $week): void
{
    $end=(new DateTimeImmutable($week))->modify('+7 days')->format('Y-m-d');
    $rows=rec_all('SELECT v.*,p.name product FROM op_tiktok_video_publications v JOIN op_products p ON p.id=v.product_id
        WHERE v.account_id=? AND v.published_day>=? AND v.published_day<? AND v.deleted=0 ORDER BY v.published_day,v.published_time,v.id',[$scope['account'],$week,$end]);
    $edit=rec_unsigned($_GET['publication']??'');
    $row=array_column($rows,null,'id')[$edit]??[];
    $posted=in_array($_POST['record_action']??'',['publication-save','publication-delete'],true);
    $value=static fn(string $field,mixed $fallback=''): mixed => $posted ? ($_POST[$field]??$fallback) : $fallback;
    $products=rec_all('SELECT id,name FROM op_products WHERE account_id=? ORDER BY name,id',[$scope['account']]);
    $query=$scope+['date'=>$week];
    ?>
    <section class="record-panel">
      <h2><?=tx('达人发布视频明细','Creator video publishing details')?></h2>
      <?php if ($rows): ?>
      <div class="record-table-wrap"><table class="record-table"><thead><tr>
        <?php foreach ([tx('达人','Creator'),tx('发布时间','Publication time'),tx('寄样商品','Sample product'),tx('发布数量','Videos published'),tx('操作','Actions')] as $label): ?><th><?=h($label)?></th><?php endforeach; ?>
      </tr></thead><tbody>
        <?php foreach ($rows as $entry): ?><tr><td><?=h('@'.$entry['handle'])?></td><td><?=h($entry['published_day'].($entry['published_time']!==null?' '.$entry['published_time']:''))?></td><td><?=h($entry['product'])?></td><td><?=h($entry['units'])?></td><td><?=rec_link('ad-spend',tx('编辑／删除','Edit / delete'),$query+['publication'=>$entry['id']])?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
      <h3><?=h($row?tx('编辑视频记录','Edit publication'):tx('新增视频记录','Add publication'))?></h3>
      <form method="post" class="record-form" action="<?=h(rec_url('ad-spend',$query+($row?['publication'=>$row['id']]:[])))?>">
        <?=csrf_field()?>
        <input type="hidden" name="week_start" value="<?=h($week)?>">
        <input type="hidden" name="publication_id" value="<?=h($value('publication_id',$row['id']??0))?>">
        <input type="hidden" name="publication_ver" value="<?=h($value('publication_ver',$row['ver']??0))?>">
        <input type="hidden" name="publication_key" value="<?=h($value('publication_key',bin2hex(random_bytes(16))))?>">
        <div class="field-grid">
          <label class="field"><?=tx('达人用户名','Creator username')?><input name="handle" value="<?=h($value('handle',$row['handle']??''))?>" required maxlength="65"></label>
          <label class="field"><?=tx('发布日期','Publication date')?><input type="date" name="published_day" min="<?=h($week)?>" max="<?=h((new DateTimeImmutable($end))->modify('-1 day')->format('Y-m-d'))?>" value="<?=h($value('published_day',$row['published_day']??$week))?>" required></label>
          <label class="field"><?=tx('发布时分（选填）','Publication time (optional)')?><input type="time" name="published_time" value="<?=h($value('published_time',$row['published_time']??''))?>"></label>
          <label class="field"><?=tx('寄样商品','Sample product')?><select name="publication_product" required><option value=""><?=tx('请选择商品','Choose a product')?></option>
            <?php foreach ($products as $product): ?><option value="<?=h($product['id'])?>"<?=rec_unsigned($value('publication_product',$row['product_id']??0))===(int)$product['id']?' selected':''?>><?=h($product['name'])?></option><?php endforeach; ?>
          </select></label>
          <label class="field"><?=tx('发布数量','Videos published')?><input type="number" name="publication_units" min="1" max="9999999" value="<?=h($value('publication_units',$row['units']??1))?>" required></label>
        </div>
        <div class="row-actions"><button class="record-button" type="submit" name="record_action" value="publication-save"><?=tx('保存视频记录','Save publication')?></button>
          <?php if ($row): ?><button class="record-button danger" type="submit" name="record_action" value="publication-delete"><?=tx('删除视频记录','Delete publication')?></button><?=rec_link('ad-spend',tx('取消编辑','Cancel edit'),$query,'record-button secondary')?><?php endif; ?>
        </div>
      </form>
    </section>
    <?php
}
