<?php
declare(strict_types=1);

function tiktok_ad_spend_page(): void
{
    [$scope,$account,$issue]=tiktok_ad_spend_context();
    if ($issue!==null || !$scope || !$account) {
        echo '<div class="record-empty">'.h($issue??tx('请先进入一个 TikTok 店铺。','Open a TikTok store first.')).'</div>';
        return;
    }
    $latestSunday=(new DateTimeImmutable('monday this week'))->modify('-1 day');
    try {
        $week=tiktok_ad_spend_selected_week();
    } catch (DomainException $error) {
        if (($_SERVER['REQUEST_METHOD']??'GET')==='GET') {
            echo '<p class="alert" role="alert">'.h($error->getMessage()).'</p>';
        }
        $week=$latestSunday->modify('-6 days');
    }
    $monday=$week->format('Y-m-d');
    $sunday=$week->modify('+6 days')->format('Y-m-d');
    $range=$monday.' – '.$sunday;
    $query=$scope+['date'=>$monday];
    $row=tiktok_ad_spend_find((int)$scope['account'],$monday);
    if (($_GET['remove']??'')==='1') {
        tiktok_ad_spend_confirm($query,$range,$row);
        return;
    }
    $notice=match ($_GET['saved']??'') {
        '1'=>tx('本周广告与视频记录已保存。','Weekly ad and video record saved.'),
        'delete'=>tx('本周广告与视频记录已删除。','Weekly ad and video record deleted.'),
        'publication'=>tx('视频发布记录已更新。','Video publication record updated.'),
        default=>'',
    };
    if ($notice!=='') echo '<p class="record-notice" role="status">'.h($notice).'</p>';
    $posted=($_POST['record_action']??'')==='save';
    $amount=$posted ? ($_POST['amount_cents']??'')
        : (isset($row['amount_cents']) ? number_format($row['amount_cents']/100,2,'.','') : '');
    $types=[
        ''=>tx('选择指标类型','Select a metric'),
        'shop_ads'=>'Shop Ads · ROAS',
        'gmv_max'=>'GMV Max · ROI',
    ];
    $savedType=$row['reported_return_type']??'';
    $type=$posted ? ($_POST['reported_return_type']??'') : $savedType;
    $savedReturn=isset($row['reported_return']) ? rtrim(rtrim(number_format($row['reported_return'],4,'.',''),'0'),'.') : '';
    $returnValue=$posted ? ($_POST['reported_return']??'') : $savedReturn;
    $savedVideo=$row['best_video_url']??'';
    $video=$posted ? ($_POST['best_video_url']??'') : $savedVideo;
    $ratio=$savedReturn;
    $ratioLabel=$savedType!=='' ? ($types[$savedType]??'') : '';
    $legacyType=$row['attribution_type']??'';
    if ($savedReturn==='' && ($row['amount_cents']??0)>0 && isset($row['attributed_sales_cents']) &&
        in_array($legacyType,['shop_ads','gmv_max'],true)) {
        $ratio=number_format($row['attributed_sales_cents']/$row['amount_cents'],2,'.','');
        $ratioLabel=$types[$legacyType].tx('（按旧记录计算）',' (calculated from prior entries)');
    }
    $version=rec_unsigned($posted ? ($_POST['ver']??'') : ($row['ver']??0));
    ?>
    <section class="record-panel">
      <div class="panel-head">
        <h2><?=h($account['name'])?></h2>
        <?=rec_link('reports',tx('打开这周周报','Open this weekly report'),$query+['period'=>'week'],'record-button secondary')?>
      </div>
      <form class="record-filter editor-period-filter" method="get">
        <input type="hidden" name="p" value="ad-spend">
        <input type="hidden" name="channel" value="<?=h($scope['channel'])?>">
        <input type="hidden" name="account" value="<?=h($scope['account'])?>">
        <div class="field">
          <label for="ad-spend-date"><?=tx('所选周内任意日期','Any date in the selected week')?></label>
          <input id="ad-spend-date" name="date" type="date" min="1900-01-01" max="<?=h($latestSunday->format('Y-m-d'))?>" value="<?=h($monday)?>" required>
        </div>
        <button class="record-button secondary" type="submit"><?=tx('打开这周','Open week')?></button>
        <?php if ($sunday!==$latestSunday->format('Y-m-d')): ?>
          <?=rec_link('ad-spend',tx('返回最近结束的一周','Return to the last completed week'),$scope,'record-button secondary')?>
        <?php endif; ?>
      </form>
    </section>
    <section class="record-panel">
      <h2><?=tx('广告与视频周结','Weekly ad and video record')?> · <?=h($range)?></h2>
      <p class="record-hint"><?=tx('按广告账户时区，从 TikTok Ads Manager 同一份周一至周日的报表抄录花费（Cost）和 ROI 或 ROAS。',
          'Use the ad account time zone and copy Cost and ROI or ROAS from the same Monday–Sunday report in TikTok Ads Manager.')?></p>
      <p class="record-hint"><?=tx('有数据的项目可先保存。未知时留空，确认为零时填 0。','Save fields as they become available. Leave unknown figures blank and enter 0 for confirmed zeroes.')?></p>
      <?php if ($ratio!=='' && $ratioLabel!==''): ?>
        <div class="record-summary"><div><span><?=h($ratioLabel)?></span><strong><?=h($ratio)?>×</strong></div></div>
      <?php endif; ?>
      <form class="record-form" method="post" action="<?=h(rec_url('ad-spend',$query))?>">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="save">
        <input type="hidden" name="week_start" value="<?=h($monday)?>">
        <input type="hidden" name="ver" value="<?=h($version)?>">
        <div class="field-grid">
          <label class="field field-wide"><?=tx('实际消耗金额（USD）','Actual spend (USD)')?>
            <input name="amount_cents" type="text" inputmode="decimal" pattern="[0-9]{1,7}(?:\.[0-9]{1,2})?"
                   title="<?=h(tx('请输入美元金额，最多两位小数','Enter a dollar amount with up to two decimal places'))?>"
                   value="<?=h(is_string($amount)?$amount:'')?>">
          </label>
          <label class="field"><?=tx('ADS 指标类型','Ads metric')?>
            <select name="reported_return_type">
              <?php foreach ($types as $key=>$label): ?>
                <option value="<?=h($key)?>"<?=$type===$key?' selected':''?>><?=h($label)?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="field"><?=tx('ADS 报表 ROI / ROAS','ROI or ROAS from Ads Manager')?>
            <input name="reported_return" type="text" inputmode="decimal" pattern="[0-9]{1,7}(?:\.[0-9]{1,4})?"
                   title="<?=h(tx('按报表填写数字，最多四位小数','Enter the reported number with up to four decimal places'))?>"
                   value="<?=h(is_string($returnValue)?$returnValue:'')?>">
          </label>
          <label class="field field-wide"><?=tx('当周最佳视频链接','Best video link for the week')?>
            <input name="best_video_url" type="url" maxlength="2048" inputmode="url" value="<?=h(is_string($video)?$video:'')?>">
          </label>
        </div>
        <div class="row-actions">
          <button class="record-button" type="submit"><?=tx('保存','Save')?></button>
          <?php if ($savedVideo!==''): ?>
            <a class="record-button secondary" href="<?=h($savedVideo)?>" target="_blank" rel="noopener noreferrer"><?=tx('打开已保存的视频','Open saved video')?></a>
          <?php endif; ?>
          <?php if ($row) echo rec_link('ad-spend',tx('删除本周记录','Delete weekly record'),$query+['remove'=>1],'record-danger'); ?>
        </div>
      </form>
    </section>
    <?php
    tiktok_video_totals_form($scope,$monday);
}

function tiktok_ad_spend_confirm(array $query,string $range,array $row): void
{
    if (!$row) {
        echo '<section class="record-panel record-empty"><strong>'.h(tx('找不到这条周结记录。','This weekly record could not be found.')).'</strong>'.
            rec_link('ad-spend',tx('返回周结','Back to weekly record'),$query).'</section>';
        return;
    }
    ?>
    <section class="record-panel">
      <h2><?=tx('删除本周广告与视频记录','Delete weekly ad and video record')?></h2>
      <p><?=h($range)?></p>
      <p class="record-hint"><?=tx('这家店铺本周保存的广告消耗、ROI / ROAS 和最佳视频链接会一并删除。',
          'This deletes the store’s saved ad spend, ROI or ROAS and best video link for the selected week.')?></p>
      <?php if (isset($row['attributed_sales_cents'])): ?>
        <p class="record-hint"><?=tx('这条周结以前保存的归因销售额也会删除。','This also deletes ad-attributed sales saved in the earlier version of this record.')?></p>
      <?php endif; ?>
      <form class="record-form" method="post" action="<?=h(rec_url('ad-spend',$query+['remove'=>1]))?>">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="delete">
        <input type="hidden" name="week_start" value="<?=h($query['date'])?>">
        <input type="hidden" name="ver" value="<?=h($row['ver'])?>">
        <div class="row-actions">
          <button class="record-button danger" type="submit"><?=tx('确认删除','Confirm deletion')?></button>
          <?=rec_link('ad-spend',tx('取消','Cancel'),$query,'record-button secondary')?>
        </div>
      </form>
    </section>
    <?php
}
