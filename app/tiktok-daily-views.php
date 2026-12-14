<?php
declare(strict_types=1);

function tiktok_daily_page(): void
{
    [$scope,$account,$issue]=tiktok_daily_context();
    if ($issue!==null || !$account || !$scope) {
        $message=$issue??tx('请先选择一个 TikTok 店铺。','Select a TikTok store first.');
        echo '<div class="record-empty">'.h($message).'</div>';
        return;
    }
    $accountId=(int)$scope['account'];
    $commentsOnly=($_GET['view']??'')==='comments';
    $today=date('Y-m-d');
    try {
        $day=tiktok_daily_selected_day();
    } catch (DomainException $error) {
        if ($_SERVER['REQUEST_METHOD']==='GET') {
            echo '<p class="alert" role="alert">'.h($error->getMessage()).'</p>';
        }
        $day=$today;
    }
    $metrics=tiktok_daily_metrics();
    $query=$scope+['day'=>$day];
    if (!$commentsOnly && ($_GET['remove']??'')==='1') {
        tiktok_daily_confirm($query,tiktok_daily_find($accountId,$day));
        return;
    }
    ?>
    <nav class="record-tabs" aria-label="<?=tx('店铺每日记录导航','Daily store record navigation')?>">
      <a href="<?=h(rec_url('tiktok-daily',$query))?>"<?=$commentsOnly?'':' class="active" aria-current="page"'?>><?=tx('每日记录表','Daily record')?></a>
      <a href="<?=h(rec_url('tiktok-daily',$query+['view'=>'comments']))?>"<?=$commentsOnly?' class="active" aria-current="page"':''?>><?=tx('刷评论记录','Comment records')?></a>
    </nav>
    <?php
    $notice=match ($_GET['saved']??'') {
        '1'=>tx('每日记录已保存，店铺数据已同步。','Daily record saved and store data updated.'),
        'delete'=>tx('每日记录已删除。','Daily record deleted.'),
        default=>'',
    };
    if ($notice!=='') echo '<p class="record-notice" role="status">'.h($notice).'</p>';
    if (!$commentsOnly) {
        tiktok_daily_date_picker($scope,$day,$today);
        $row=tiktok_daily_find($accountId,$day);
        tiktok_daily_form($query,$row,$metrics,tiktok_daily_legacy_totals($accountId,$day),
            tiktok_daily_plans($accountId,$day),tiktok_daily_refund_rows($accountId,$day),rec_rel_options('product',$scope));
    }
    tiktok_daily_history_table($query,$metrics,$commentsOnly);
}

function tiktok_daily_date_picker(array $scope,string $day,string $today): void
{
    ?>
    <section class="record-panel">
      <form class="record-filter editor-period-filter" method="get">
        <input type="hidden" name="p" value="tiktok-daily">
        <input type="hidden" name="channel" value="<?=h($scope['channel'])?>">
        <input type="hidden" name="account" value="<?=h($scope['account'])?>">
        <div class="field">
          <label for="tiktok-daily-date"><?=tx('记录日期','Record date')?></label>
          <input id="tiktok-daily-date" name="day" type="date" min="1900-01-01" max="<?=h($today)?>" required value="<?=h($day)?>">
        </div>
        <button class="record-button secondary" type="submit"><?=tx('查看这一天','Open date')?></button>
        <?php if ($day!==$today) echo rec_link('tiktok-daily',tx('返回今天','Back to today'),$scope,'record-button secondary'); ?>
      </form>
    </section>
    <?php
}

function tiktok_daily_form(array $query,array $row,array $metrics,array $legacy,array $plans,array $refunds,array $products): void
{
    $posted=($_POST['record_action']??'')==='save';
    $version=rec_unsigned($posted ? ($_POST['ver']??'') : ($row['ver']??0));
    $checks=$posted && is_array($_POST['complete_plan']??null) ? $_POST['complete_plan'] : [];
    $connection=creator_contact_day($query['account'],$query['day']);
    $contactCount=$row['connected_creators']??$connection['connected']??'';
    $contactVersion=$posted?rec_unsigned($_POST['observed_ver']??0):($connection['ver']??0);
    ?>
    <form class="record-form" method="post" action="<?=h(rec_url('tiktok-daily',$query))?>" data-tiktok-daily-form>
      <?=csrf_field()?>
      <input type="hidden" name="record_action" value="save">
      <input type="hidden" name="day" value="<?=h($query['day'])?>">
      <input type="hidden" name="ver" value="<?=h($version)?>">
      <input type="hidden" name="observed_ver" value="<?=h($contactVersion)?>">
      <section class="record-panel">
        <h2><?=tx('当日数据','Daily totals')?> · <?=h($query['day'])?></h2>
        <p class="record-hint"><?=tx('请填写各项当天合计。当天没有发生的项目填 0。','Enter a total for every field. Use 0 for any item with no activity that day.')?></p>
        <div class="field-grid">
          <?php foreach ($metrics as $field=>$label):
              $isMoney=in_array($field,['ad_topup_cents','sales_amount_cents'],true);
              $saved=$field==='connected_creators'?$contactCount:($row[$field]??'');
              $fallback=$legacy[$field]??null;
              $detail=$fallback;
              $help=match ($field) {
                  'owned_videos_published'=>tx('按自营视频的实际发布日期登记。','Count in-house videos on their actual publication date.'),
                  'recovered_videos'=>tx('按实际发布日期填当天总数。已在合作跟进登记的发布数量不会重复相加。','Enter the daily total. Videos in follow-up are not added twice.'),
                  'connected_creators'=>tx('只填新建联人数。追加合作在「每日达人数据」登记。','First contacts only. Log repeats under Daily creator activity.'),
                  'ad_topup_cents'=>tx('填写当天到账的广告充值总额（USD）。广告实际扣费以平台消耗记录为准。',
                      'Enter the total credited to the ad account that day (USD). Use the platform spend records for actual ad charges.'),
                  'sales_amount_cents'=>tx('填写当天的销售额（USD），商品退款在下方单独登记。',
                      'Enter sales for the day (USD). Record product refunds below.'),
                  default=>'',
              };
              if ($isMoney) {
                  if ($saved!=='') $saved=number_format($saved/100,2,'.','');
                  if ($fallback!==null) {
                      $detail=rec_cash((int)$fallback);
                      $fallback=number_format($fallback/100,2,'.','');
                      if ($saved==='') $saved=$fallback;
                  }
              }
              if ($detail!==null) $help=trim($help.' '.tx('当天明细合计 '.$detail,'Total in store details '.$detail));
              $value=$posted ? ($_POST[$field]??'') : $saved;
              $formatHint=$isMoney
                  ? tx('请输入美元金额，最多两位小数','Enter a dollar amount with up to two decimal places')
                  : tx('请输入 0 至 9999999 的整数','Enter a whole number from 0 to 9,999,999'); ?>
            <div class="field">
              <label for="daily-<?=h($field)?>"><?=h($label)?></label>
              <input id="daily-<?=h($field)?>" name="<?=h($field)?>" type="text" inputmode="<?=$isMoney?'decimal':'numeric'?>"
                     pattern="<?=$isMoney?'[0-9]{1,7}(?:\.[0-9]{1,2})?':'[0-9]{1,7}'?>" title="<?=h($formatHint)?>" required
                     value="<?=h(is_scalar($value)?$value:'')?>"<?=$fallback!==null ? ' placeholder="'.h($fallback).'"' : ''?>
                     <?=$help!=='' ? 'aria-describedby="daily-hint-'.h($field).'"' : ''?>>
              <?php if ($help!==''): ?>
                <small id="daily-hint-<?=h($field)?>"><?=h($help)?></small>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <?php creator_contact_fields('connected_creators',creator_contact_rows($query['account'],$query['day'],$posted),$products,(int)$contactCount); ?>
        </div>
      </section>
      <?php tiktok_daily_refund_fields($query,$row,$refunds,$products,$posted); ?>
      <?php tiktok_daily_plan_table($plans,$checks); ?>
      <div class="row-actions">
        <button class="btn btn-primary" type="submit"><?=tx('保存每日记录','Save daily record')?></button>
        <span class="muted" role="status" data-daily-validation
              data-invalid-label="<?=h(tx('请检查 ','Check '))?>"></span>
        <?php if ($row) echo rec_link('tiktok-daily',tx('删除每日记录','Delete daily record'),$query+['remove'=>1],'record-danger'); ?>
      </div>
    </form>
    <?php
}

function tiktok_daily_refund_fields(array $query,array $row,array $refunds,array $products,bool $posted): void
{
    $choice=$posted ? ($_POST['has_refunds']??null) : ($row['has_refunds']??null);
    $choice=is_scalar($choice) ? (string)$choice : '';
    $show=$choice==='1';
    $limit=min(50,count($products));
    if ($posted) {
        $ids=$_POST['refund_product_id']??[];
        $amounts=$_POST['refund_amount_cents']??[];
        $refunds=[];
        if (is_array($ids) && is_array($amounts)) {
            for ($i=0,$size=min(50,max(count($ids),count($amounts)));$i<$size;$i++) {
                $refunds[]=['product_id'=>$ids[$i]??'', 'amount'=>$amounts[$i]??''];
            }
        }
    }
    ?>
    <section class="record-panel">
      <h2><?=tx('当天商品退款','Daily product refunds')?></h2>
      <div class="field-grid">
        <label class="field">
          <span><?=tx('当天有商品退款吗？','Were any products refunded that day?')?></span>
          <select name="has_refunds" required>
            <option value=""><?=tx('请选择','Select one')?></option>
            <option value="0"<?=$choice==='0'?' selected':''?>><?=tx('无退款','No refunds')?></option>
            <option value="1"<?=$show?' selected':''?>><?=tx('有退款','Refunds issued')?></option>
          </select>
        </label>
      </div>
      <?php if (!$show): ?>
        <noscript><p class="record-hint"><?=tx('选择有退款后提交表单，可继续填写退款商品和金额。','Choose refunds issued and submit the form to open the product and amount fields.')?></p></noscript>
      <?php endif; ?>
      <fieldset data-daily-refunds data-limit="<?=h($limit)?>" aria-label="<?=h(tx('退款商品与金额','Products and refund amounts'))?>"
                data-duplicate-label="<?=h(tx('同一商品的退款请合并到一行。','Combine refunds for the same product in one row.'))?>"
                style="border:0;padding:0;margin:0;min-inline-size:0"<?=$show?'':' hidden disabled'?>>
        <?php if (!$products): ?>
          <p class="record-hint"><?=tx('请先添加本店铺的商品。','Add products to this store first.')?>
            <?=rec_link('products',tx('打开商品目录','Open product catalog'),array_intersect_key($query,['channel'=>true,'account'=>true]))?>
          </p>
        <?php else: ?>
          <p class="record-hint"><?=tx('同一商品有多笔退款时，请填写当天的退款合计。','For multiple refunds of the same product, enter the day’s total for that product.')?></p>
        <?php endif; ?>
        <div data-daily-refund-rows>
          <?php foreach ($refunds?:[[]] as $item) tiktok_daily_refund_row($item,$products); ?>
        </div>
        <div class="row-actions">
          <button type="button" class="record-button secondary" data-daily-refund-add hidden><?=tx('添加退款商品','Add refunded product')?></button>
        </div>
        <template data-daily-refund-template><?php tiktok_daily_refund_row([],$products); ?></template>
      </fieldset>
    </section>
    <?php
}

function tiktok_daily_refund_row(array $row,array $products): void
{
    $id=rec_unsigned($row['product_id']??'');
    $amount=$row['amount']??(isset($row['amount_cents']) ? number_format($row['amount_cents']/100,2,'.','') : '');
    ?>
    <div class="field-grid" data-daily-refund-row>
      <label class="field"><span><?=tx('退款商品','Refunded product')?></span>
        <select name="refund_product_id[]" required>
          <option value=""><?=tx('请选择商品','Select a product')?></option>
          <?php foreach ($products as $productId=>$name): ?>
            <option value="<?=h($productId)?>"<?=$id===(int)$productId?' selected':''?>><?=h($name)?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field"><span><?=tx('退款金额（USD）','Refund amount (USD)')?></span>
        <input name="refund_amount_cents[]" type="text" inputmode="decimal"
               pattern="(?!0{1,7}(?:\.0{1,2})?$)[0-9]{1,7}(?:\.[0-9]{1,2})?"
               title="<?=h(tx('请输入大于 0 的美元金额，最多两位小数','Enter a dollar amount greater than zero with up to two decimal places'))?>"
               value="<?=h(is_scalar($amount)?$amount:'')?>" required>
      </label>
      <div class="row-actions field-wide">
        <button type="button" class="record-button secondary" data-daily-refund-remove hidden><?=tx('移除这一行','Remove this row')?></button>
      </div>
    </div>
    <?php
}

function tiktok_daily_plan_table(array $plans,array $checks): void
{
    ?>
    <section class="record-panel">
      <div class="panel-head"><h2><?=tx('计划完成情况','Plan progress')?></h2></div>
      <?php if (!$plans): ?>
        <div class="record-empty"><?=tx('这一天没有对应的周计划或月计划。','There are no weekly or monthly plans for this date.')?></div>
      <?php else: ?>
        <p class="record-hint"><?=tx('勾选已完成的计划。两店共同计划的完成状态会同步到两个店铺。','Select completed plans. Completing a shared plan updates both stores.')?></p>
        <div class="field-grid">
          <div class="record-table-wrap field-wide"><table class="record-table">
            <thead><tr>
              <th scope="col"><?=tx('计划内容','Plan details')?></th>
              <th scope="col"><?=tx('计划周期','Plan period')?></th>
              <th scope="col"><?=tx('当前状态','Current status')?></th>
              <th scope="col"><?=tx('标记完成','Mark complete')?></th>
            </tr></thead>
            <tbody>
              <?php foreach ($plans as $plan):
                  $status=$plan['status'];
                  $label=match ($status) {
                      'done'=>tx('已完成','Completed'),
                      'missed'=>tx('未完成','Unfinished'),
                      default=>tx('进行中','In progress'),
                  };
                  $key=$plan['id'].':'.$plan['ver']; ?>
                <tr>
                  <td>
                    <div class="plan-content"><?=h($plan['title'])?></div>
                    <span class="record-chip"><?=h($plan['shared']?tx('两店共同计划','Shared by both stores'):tx('单店计划','Single-store plan'))?></span>
                  </td>
                  <td><?=h($plan['period']==='week'?tx('周计划','Weekly'):tx('月计划','Monthly'))?><br><?=h(rec_plan_range($plan['period'],$plan['start_date']))?></td>
                  <td><span class="record-chip <?=h($status)?>"><?=h($label)?></span></td>
                  <td>
                    <?php if ($status==='open'): ?>
                      <label>
                        <input type="checkbox" name="complete_plan[]" value="<?=h($key)?>"<?=in_array($key,$checks,true)?' checked':''?>
                               aria-label="<?=h(tx('标记完成 ','Mark complete ').$plan['title'])?>">
                        <?=tx('已完成','Done')?>
                      </label>
                    <?php else: ?>—<?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
      <?php endif; ?>
    </section>
    <?php
}

function tiktok_daily_history_table(array $query,array $metrics,bool $commentsOnly): void
{
    $page=max(1,min(1000000,rec_unsigned($_GET['pg']??'')));
    $pageSize=30;
    $history=tiktok_daily_history((int)$query['account'],$pageSize+1,($page-1)*$pageSize,$commentsOnly);
    $shown=$commentsOnly?array_intersect_key($metrics,['commission_comments'=>true]):$metrics;
    $paging=$commentsOnly?$query+['view'=>'comments']:$query;
    ?>
    <section class="record-panel">
      <div class="panel-head">
        <h2><?=h($commentsOnly?tx('每日评论数量','Daily comment counts'):tx('每日记录历史','Daily record history'))?></h2>
        <?php if ($commentsOnly) echo rec_link('tiktok-daily',tx('填写每日记录','Open daily record'),$query,'record-button secondary'); ?>
      </div>
      <?php if (!$history): ?>
        <div class="record-empty"><?=h($commentsOnly?tx('暂无刷评论记录。','No comment records yet.'):tx('暂无每日记录。','No daily records yet.'))?></div>
      <?php else: ?>
        <div class="record-table-wrap"><table class="record-table">
          <thead><tr>
            <th scope="col"><?=tx('日期','Date')?></th>
            <?php foreach ($shown as $label): ?><th scope="col"><?=h($label)?></th><?php endforeach; ?>
            <?php if (!$commentsOnly): ?><th scope="col"><?=tx('商品退款','Product refunds')?></th><?php endif; ?>
            <th scope="col"><?=tx('操作','Actions')?></th>
          </tr></thead>
          <tbody>
            <?php foreach (array_slice($history,0,$pageSize) as $item):
                $recordQuery=['day'=>$item['day'],'pg'=>$page]+$query; ?>
              <tr>
                <td><?=h($item['day'])?></td>
                <?php foreach ($shown as $field=>$label):
                    $value=$item[$field]??null;
                    if ($value!==null && in_array($field,['ad_topup_cents','sales_amount_cents'],true)) $value=rec_cash((int)$value); ?>
                  <td><?=h($value??'—')?></td>
                <?php endforeach; ?>
                <?php if (!$commentsOnly): ?>
                  <td><?=h(match ((string)($item['has_refunds']??'')) {
                      '1'=>isset($item['refund_total_cents'])?rec_cash((int)$item['refund_total_cents']):tx('有退款','Refunds issued'),
                      '0'=>tx('无退款','No refunds'),
                      default=>'—',
                  })?></td>
                <?php endif; ?>
                <td><div class="row-actions">
                  <?=rec_link('tiktok-daily',tx('编辑','Edit'),$recordQuery)?>
                  <?php if (!$commentsOnly) echo rec_link('tiktok-daily',tx('删除','Delete'),$recordQuery+['remove'=>1],'record-danger'); ?>
                </div></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
      <?php if ($page>1 || count($history)>$pageSize): ?>
        <nav class="record-pager" aria-label="<?=tx('记录分页','Record pages')?>">
          <?php if ($page>1) echo rec_link('tiktok-daily',tx('上一页','Previous'),$paging+['pg'=>$page-1]); ?>
          <span><?=$page?></span>
          <?php if (count($history)>$pageSize) echo rec_link('tiktok-daily',tx('下一页','Next'),$paging+['pg'=>$page+1]); ?>
        </nav>
      <?php endif; ?>
    </section>
    <?php
}

function tiktok_daily_confirm(array $query,array $row): void
{
    if (!$row) {
        echo '<section class="record-panel record-empty"><strong>'.h(tx('找不到这条每日记录。','This daily record could not be found.')).'</strong>'.
            rec_link('tiktok-daily',tx('返回每日记录','Back to daily records'),$query).'</section>';
        return;
    }
    ?>
    <section class="record-panel">
      <h2><?=tx('删除每日记录','Delete daily record')?> · <?=h($query['day'])?></h2>
      <p class="record-hint"><?=tx('删除后，店铺和周报的数据会恢复按原明细计算。已更新的计划状态会保留。','After deletion, store and report totals will use the original details. Updated plan statuses will remain in place.')?></p>
      <form class="record-form" method="post" action="<?=h(rec_url('tiktok-daily',$query+['remove'=>1]))?>">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="delete">
        <input type="hidden" name="day" value="<?=h($query['day'])?>">
        <input type="hidden" name="ver" value="<?=h($row['ver'])?>">
        <div class="row-actions">
          <button class="record-button danger" type="submit"><?=tx('确认删除','Confirm deletion')?></button>
          <?=rec_link('tiktok-daily',tx('取消','Cancel'),$query,'record-button secondary')?>
        </div>
      </form>
    </section>
    <?php
}
