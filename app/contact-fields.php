<?php
declare(strict_types=1);

function creator_contact_fields(string $countName,array $rows,array $products,int $historicalCount=0): void
{
    // Only omit the shop prefix if every sample comes from the same shop.
    $shops=array_unique(array_map(static fn($label)=>explode(' · ',$label,2)[0],$products));
    if (count($shops)===1) {
        foreach ($products as $id=>$label) $products[$id]=explode(' · ',$label,2)[1]??$label;
    }
    ?>
    <div class="contact-fields field-wide" data-contact-count="<?=h($countName)?>"
         data-historical="<?=$rows?0:$historicalCount?>">
      <?php if (!$rows && $historicalCount>0): ?>
        <div class="row-actions" data-contact-history>
          <span class="muted"><?=tx('历史记录仅保存了人数。','Only the total was recorded for this date.')?></span>
          <button type="button" class="record-button secondary"><?=tx('补录明细','Add details')?></button>
        </div>
      <?php endif; ?>
      <p class="alert" role="status" data-contact-warning hidden><?=tx(
        '保存后将移除未保留的合作跟进和关联的待报销单。请确认后再保存。',
        'Saving will remove the omitted collaborations and their pending reimbursements. Review the changes before saving.'
      )?></p>
      <div data-contact-list>
        <?php foreach (array_values($rows) as $index=>$row) creator_contact_card($index,is_array($row)?$row:[],$products); ?>
      </div>
      <template><?php creator_contact_card(0,[],$products); ?></template>
      <input type="hidden" name="contacts_complete" value="1">
    </div>
    <?php
}

function creator_payout_hint(): string
{
    return tx('确认已付款并选择付款方式后，合作总额才会计入待报销。',
        'The full fee enters pending reimbursements once you confirm payment and select a method.');
}

function creator_payout_fields(bool $hasFee,array $row,string $prefix=''): void
{
    $name=static fn($key)=>$prefix===''?$key:$prefix.'['.$key.']';
    $method=$row['payment_method']??'';
    $paid=$hasFee && ($row['creator_paid']??($method!==''?'yes':'no'))==='yes';
    ?>
    <label class="field" <?=$hasFee?'':'hidden'?>><span><?=tx('是否已给达人付款','Has the creator been paid?')?></span>
      <select name="<?=h($name('creator_paid'))?>" <?=$hasFee?'required':'disabled'?>>
        <option value="no" <?=$paid?'':'selected'?>><?=tx('否','No')?></option>
        <option value="yes" <?=$paid?'selected':''?>><?=tx('是','Yes')?></option>
      </select>
    </label>
    <label class="field" <?=$paid?'':'hidden'?>><span><?=tx('付款方式','Payment method')?></span>
      <select name="<?=h($name('payment_method'))?>" <?=$paid?'required':'disabled'?>>
        <option value=""><?=tx('请选择付款方式','Choose a payment method')?></option>
        <?php foreach (creator_payout_methods() as $key=>$label): ?>
          <option value="<?=$key?>" <?=$paid && $method===$key?'selected':''?>><?=h($label)?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if ($prefix===''): ?>
      <small class="muted field-wide" data-visible-when="paid=yes" <?=$hasFee?'':'hidden'?>><?=h(creator_payout_hint())?></small>
    <?php endif; ?>
    <?php
}

function creator_contact_card(int $index,array $row,array $products): void
{
    $prefix='contacts['.$index.']';
    $value=static fn($key,$default='')=>is_scalar($row[$key]??null)?(string)$row[$key]:$default;
    $domestic=$value('origin')==='domestic';
    $paid=$value('paid');
    $selected=array_filter(is_array($row['product_ids']??null)?$row['product_ids']:[],'is_scalar');
    ?>
    <fieldset class="contact-card">
      <legend><?=tx('达人 ','Creator ')?><span data-contact-index><?=$index+1?></span></legend>
      <button type="button" class="record-danger" data-contact-remove><?=tx('移除','Remove')?></button>
      <input type="hidden" name="<?=$prefix?>[id]" value="<?=h($value('id','0'))?>">
      <input type="hidden" name="<?=$prefix?>[ver]" value="<?=h($value('ver','0'))?>">
      <div class="contact-grid">
        <label class="field"><span><?=tx('达人用户名','Creator username')?></span>
          <input type="text" name="<?=$prefix?>[handle]" value="<?=h($value('handle'))?>" maxlength="65"
                 pattern="@?[a-zA-Z0-9._]{1,64}" title="<?=tx('请输入英文字母、数字、点或下划线，开头可带 @。','Use letters, numbers, periods or underscores, optionally starting with @.')?>"
                 placeholder="@username" autocomplete="off" autocapitalize="none" spellcheck="false" required>
        </label>
        <label class="field"><span><?=tx('达人地区','Creator location')?></span>
          <select name="<?=$prefix?>[origin]" required>
            <option value="foreign"><?=tx('国外达人','International')?></option>
            <option value="domestic" <?=$domestic?'selected':''?>><?=tx('国内达人','China')?></option>
          </select>
        </label>
        <label class="field"><span><?=tx('约定视频数量（条）','Agreed videos')?></span>
          <input type="number" name="<?=$prefix?>[agreed_videos]" value="<?=h($value('agreed_videos'))?>"
                 min="1" max="9999999" step="1" inputmode="numeric" required>
        </label>
        <label class="field"><span><?=tx('是否付费','Payment')?></span>
          <select name="<?=$prefix?>[paid]" required>
            <option value=""><?=tx('请选择','Select')?></option>
            <option value="no" <?=$paid==='no'?'selected':''?>><?=tx('免费','Free')?></option>
            <option value="yes" <?=$paid==='yes'?'selected':''?>><?=tx('付费','Paid')?></option>
          </select>
        </label>
        <label class="field" <?=$paid==='yes'?'':'hidden'?>><span><?=tx('付费币种','Currency')?></span>
          <select name="<?=$prefix?>[fee_currency]" <?=$paid==='yes'?'required':'disabled'?>>
            <option value="USD"><?=tx('美元（USD）','USD')?></option>
            <option value="CNY" <?=$value('fee_currency',$domestic?'CNY':'USD')==='CNY'?'selected':''?>><?=tx('人民币（CNY）','CNY')?></option>
          </select>
        </label>
        <label class="field" <?=$paid==='yes'?'':'hidden'?>><span><?=tx('付费金额（总额）','Total fee')?></span>
          <input type="number" name="<?=$prefix?>[fee_cents]" value="<?=h($value('fee_cents'))?>"
                 min="0.01" max="9999999.99" step="0.01" inputmode="decimal" <?=$paid==='yes'?'required':'disabled'?>>
        </label>
        <?php creator_payout_fields($paid==='yes',$row,$prefix); ?>
      </div>
      <small class="muted" data-contact-fee-note <?=$paid==='yes'?'':'hidden'?>><?=h(creator_payout_hint())?></small>
      <fieldset class="contact-samples" <?=$paid===''?'disabled hidden':''?>>
        <legend><?=tx('寄样产品','Sample products')?> <small><?=tx('至少选一款，可多选','Choose one or more')?></small></legend>
        <div>
          <?php foreach ($products as $id=>$label): ?>
            <label><input type="checkbox" name="<?=$prefix?>[product_ids][]" value="<?=(int)$id?>" <?=in_array($id,$selected)?'checked':''?>>
              <span><?=h($label)?></span></label>
          <?php endforeach; ?>
          <?php if (!$products): ?><span class="muted"><?=tx('暂无可选商品，请先添加商品。','Add products before selecting samples.')?></span><?php endif; ?>
        </div>
      </fieldset>
    </fieldset>
    <?php
}

function creator_fee_totals(array $rows): string
{
    $fees=['USD'=>0,'CNY'=>0];
    foreach ($rows as $row) $fees[$row['fee_currency']]+=(int)$row['fee_cents'];
    $text=[];
    if ($fees['USD'] || !$fees['CNY']) $text[]=rec_cash($fees['USD'],'$');
    if ($fees['CNY']) $text[]=rec_cash($fees['CNY'],'¥');
    return implode(' / ',$text);
}

function creator_deal_summary(int $shop,array $month): void
{
    $rows=rec_all('SELECT fee_currency,SUM(fee_cents) fee_cents,COUNT(original_id) repeats
        FROM op_creator_collaborations WHERE account_id=? AND created_day>=? AND created_day<? GROUP BY fee_currency',
        [$shop,...$month]);
    $pending=(int)rec_scalar('SELECT SUM(MAX(0,w.agreed_videos-w.videos-COALESCE(
        (SELECT SUM(e.units) FROM op_creator_extra_publications e WHERE e.collaboration_id=w.id),0)))
        FROM op_creator_collaborations w WHERE w.account_id=? AND w.agreed_videos IS NOT NULL',[$shop]);
    ?>
    <div><span><?=tx('本月追加合作','Repeat collaborations this month')?></span><strong><?=array_sum(array_column($rows,'repeats'))?></strong></div>
    <div><span><?=tx('本月达人合作费用','Creator fees this month')?></span><strong><?=h(creator_fee_totals($rows))?></strong></div>
    <div><span><?=tx('本月达人发布视频','Creator videos published this month')?></span><strong><?=tiktok_daily_total($shop,'recovered_videos',$month)?></strong></div>
    <div><span><?=tx('累计待发布视频','Outstanding videos')?></span><strong><?=$pending?></strong></div>
    <?php
}

function creator_deal_list(array $scope,int $root=0): void
{
    $shop=$scope['account'];
    $search=is_string($_GET['creator_search']??null)?trim($_GET['creator_search']):'';
    $query=$scope+['creator_search'=>$search];
    $where="FROM op_creator_collaborations w LEFT JOIN op_creators c ON c.id=w.creator_id AND c.account_id=w.account_id
        WHERE w.account_id=? AND instr(lower(COALESCE(w.contact_handle,NULLIF(c.handle,''),c.name)),lower(?))>0";
    $group='COALESCE(w.original_id,w.id)';
    $params=[$shop,$search];
    if ($root) {
        $where.=" AND $group=CAST(? AS INTEGER)";
        $params[]=$root;
    }
    $count=(int)rec_scalar("SELECT COUNT(DISTINCT $group) $where",$params);
    [$offset,$pager]=creator_pager('outreach',$query,$count,'follow_pg');
    $samples=creator_sample_product_names_sql('d');
    $rows=rec_all("WITH groups AS (SELECT $group root,MAX(w.id) latest $where GROUP BY root ORDER BY latest DESC LIMIT 25 OFFSET ?)
        SELECT d.*,COALESCE(d.contact_handle,NULLIF(c.handle,''),c.name) creator_name,g.root,$samples product_name
        FROM groups g JOIN op_creator_collaborations d ON COALESCE(d.original_id,d.id)=g.root
        LEFT JOIN op_creators c ON c.id=d.creator_id AND c.account_id=d.account_id
        WHERE d.account_id=? ORDER BY g.latest DESC,d.deal_no", [...$params,$offset,$shop]);
    $groups=[];
    foreach ($rows as $row) {
        $row['posts']=creator_publication_rows((int)$row['id']);
        $row['published']=array_sum(array_column($row['posts'],'videos'));
        $groups[$row['root']][]=$row;
    }
    ?>
    <section class="record-panel" id="follow-up">
      <div class="panel-head"><h2><?=$root?tx('达人合作详情','Collaboration history'):tx('合作跟进','Collaboration follow-up')?></h2>
        <?php if ($root): ?>
          <?=rec_link('outreach',tx('返回合作跟进','Back to follow-up'),$scope,'record-button secondary')?>
        <?php else: ?>
        <form method="get" action="#follow-up" class="record-filter">
          <?php foreach (['p'=>'outreach']+$scope as $key=>$value): ?><input type="hidden" name="<?=h($key)?>" value="<?=h($value)?>"><?php endforeach; ?>
          <label class="field"><input name="creator_search" type="search" value="<?=h($search)?>" aria-label="<?=tx('达人用户名','Creator username')?>" placeholder="<?=tx('搜索达人用户名','Search usernames')?>"></label>
          <button class="record-button secondary"><?=tx('搜索','Search')?></button>
          <?php if ($search!=='') echo rec_link('outreach',tx('全部','All'),$scope); ?>
        </form>
        <?php endif; ?>
      </div>
      <?php if (!$groups): ?><div class="record-empty"><?=tx('暂无合作跟进记录','No collaborations yet')?></div><?php endif; ?>
      <?php foreach ($groups as $items):
          $latest=$items[count($items)-1];
          $pending=array_sum(array_map(static fn($d)=>max(0,(int)$d['agreed_videos']-$d['published']),$items));
          $origin=creator_contact_origins()[$latest['origin']??$latest['legacy_origin']]??'';
          $canRepeat=preg_match('/^@?[a-z0-9._]{1,64}$/iD',$latest['creator_name']); ?>
        <section class="deal-group">
          <div class="row-actions">
            <strong><?=$root?h($latest['creator_name']):rec_link('outreach',$latest['creator_name'],$scope+['mode'=>'creator','deal'=>$latest['root']])?></strong>
            <?php if ($origin): ?><span class="record-chip"><?=h($origin)?></span><?php endif; ?>
            <span class="muted"><?=h(tx(count($items).' 次合作',count($items).' deals').' · '.creator_fee_totals($items))?></span>
            <span class="muted"><?=h(tx('已发布 '.array_sum(array_column($items,'published')).' 条',array_sum(array_column($items,'published')).' published'))?></span>
            <?php if ($pending): ?><span class="deal-pending"><?=h(tx('待发布 '.$pending.' 条',$pending.' outstanding'))?></span><?php endif; ?>
            <?php if ($canRepeat) echo rec_link('outreach',tx('＋ 追加合作','+ Add collaboration'),$scope+['mode'=>'repeat','deal'=>$latest['id']],'record-button secondary'); ?>
          </div>
          <div class="record-table-wrap"><table class="record-table deal-table">
            <thead><tr><?php foreach ([tx('合作日期','Date'),tx('寄样产品','Samples'),tx('合作费用','Fee'),tx('已发布 / 约定','Published / agreed'),
                tx('视频状态','Status'),tx('发布明细','Publications'),tx('操作','Actions')] as $label): ?><th><?=h($label)?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($items as $item):
                $known=$item['agreed_videos']!==null;
                $done=$item['published'] && (!$known || $item['published']>=$item['agreed_videos']);
                $status=!$item['published']?tx('视频未发布','Unpublished'):($done?tx('已发布','Published'):tx('部分发布','Partly published'));
                $fee=$item['fee_cents']===null?tx('免费','Free'):creator_fee_totals([$item]);
                $id=(int)$item['id']; ?>
              <tr>
                <td><?=h($item['created_day'])?><small><?=h(tx('第 '.$item['deal_no'].' 次合作','Deal #'.$item['deal_no']))?></small>
                  <?php if ($item['registered_at']): ?><small><?=tx('登记 ','Logged ')?><?=h(substr($item['registered_at'],0,16))?></small><?php endif; ?></td>
                <td><?=h($item['product_name']??'—')?><small><?=h($item['product_id']?creator_shipment_choices()[$item['shipped']?'yes':'no']:'')?></small></td>
                <td><?=h($fee)?><?php if ($item['fee_cents']!==null): ?>
                  <small><?=h($item['payment_method']===null?tx('未付款','Unpaid'):
                      tx('已付款','Paid').' · '.creator_payout_methods()[$item['payment_method']])?></small>
                <?php endif; ?></td>
                <td><?=h($item['published'].' / '.($item['agreed_videos']??'—'))?></td>
                <td><span class="record-chip <?=$done?'done':'deal-pending'?>"><?=h($status)?></span></td>
                <td><?php if (!$item['posts']) echo '—'; foreach ($item['posts'] as $post): ?><div><?=h($post['day'].' × '.$post['videos'])?></div><?php endforeach; ?></td>
                <td><div class="row-actions">
                  <?php if (creator_has_publication_log($item)) echo rec_link('outreach',tx('登记发布','Log videos'),$scope+['mode'=>'publish','deal'=>$id]); ?>
                  <?=rec_link('outreach',tx('编辑','Edit'),$scope+['edit'=>$id])?>
                  <?=rec_link('outreach',tx('删除','Delete'),$scope+['remove'=>$id],'record-danger')?>
                </div></td>
              </tr>
            <?php endforeach; ?></tbody>
          </table></div>
        </section>
      <?php endforeach; ?>
      <?=$pager?>
    </section>
    <?php
}

function creator_deal_form(array $scope,array $row,bool $repeat): void
{
    $products=rec_rel_options('product',$scope);
    $posted=isset($_POST['record_action']);
    $selected=$posted?($_POST['product_ids']??[]):creator_sample_product_ids($row);
    $selected=is_array($selected)?array_map('rec_unsigned',$selected):[];
    $paid=$_POST['paid']??($row['fee_cents']!==null?'yes':'no');
    $fee=$_POST['fee_cents']??(!$repeat && $row['fee_cents']!==null?number_format($row['fee_cents']/100,2,'.',''):'');
    $key=$_POST['request_key']??'';
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) $key=bin2hex(random_bytes(16));
    $day=$_POST['created_day']??($repeat?date('Y-m-d'):$row['created_day']);
    $first=!$repeat && !$row['original_id'];
    ?>
    <section class="record-panel">
      <h2><?=h(($repeat?tx('追加合作','Add collaboration'):tx('编辑合作','Edit collaboration')).' · '.$row['creator_name'])?></h2>
      <?php if ($repeat): ?><p class="record-hint"><?=tx('追加合作不增加建联人数，每次合作单独记录付款。','Repeat deals do not count as new contacts. Record payment separately for each deal.')?></p><?php endif; ?>
      <?php if ($first): ?><p class="record-hint"><?=rec_link('outreach',tx('修改建联日期或用户名','Edit contact date or username'),$scope+['mode'=>'new','type'=>'daily','day'=>$day])?></p><?php endif; ?>
      <form class="record-form" method="post">
        <?php creator_action_fields($repeat?'repeat-add':'deal-edit',$row); ?>
        <?php if ($repeat): ?><input type="hidden" name="request_key" value="<?=h($key)?>"><?php endif; ?>
        <div class="field-grid">
          <label class="field"><?=tx('合作日期','Collaboration date')?>
            <input type="date" name="created_day" value="<?=h(is_string($day)?$day:'')?>" max="<?=date('Y-m-d')?>" required <?=$first?'readonly':''?>>
          </label>
          <?php creator_control('origin',tx('达人地区','Location'),'enum',$_POST['origin']??$row['origin']??$row['legacy_origin']??'foreign',true,creator_contact_origins()); ?>
          <?php creator_control('agreed_videos',tx('约定视频数量（条）','Agreed videos'),'positive',$_POST['agreed_videos']??($repeat?'':$row['agreed_videos'])); ?>
          <?php creator_control('paid',tx('是否付费','Payment'),'enum',$paid,true,['no'=>tx('免费','Free'),'yes'=>tx('付费','Paid')]); ?>
          <div class="field" data-visible-when="paid=yes" <?=$paid==='yes'?'':'hidden'?>>
            <?php creator_control('fee_currency',tx('付费币种','Currency'),'enum',creator_saved_value('fee_currency',$row,'USD'),true,creator_fee_currencies()); ?>
          </div>
          <div class="field" data-visible-when="paid=yes" <?=$paid==='yes'?'':'hidden'?>>
            <?php creator_control('fee_cents',tx('本次合作总额','Total fee for this deal'),'amount',$fee); ?>
          </div>
          <?php creator_payout_fields($paid==='yes',$posted?$_POST:($repeat?[]:$row)); ?>
          <fieldset class="contact-samples field-wide">
            <legend><?=tx('寄样产品（可多选）','Sample products (select one or more)')?></legend>
            <div><?php foreach ($products as $id=>$name): ?>
              <label><input type="checkbox" name="product_ids[]" value="<?=(int)$id?>" <?=in_array($id,$selected,true)?'checked':''?>>
                <?=h(explode(' · ',$name,2)[1]??$name)?></label>
            <?php endforeach; ?></div>
          </fieldset>
          <?php creator_control('shipped',tx('寄样状态','Sample status'),'enum',$_POST['shipped']??(!$repeat && $row['shipped']?'yes':'no'),true,creator_shipment_choices()); ?>
        </div>
        <?php creator_form_buttons('outreach',$scope); ?>
      </form>
    </section>
    <?php
}

function creator_publication_line(array $item,string $start): void
{
    ?>
    <div class="publication-line">
      <label class="field"><?=tx('发布日期','Published on')?>
        <input name="publish_day[]" type="date" min="<?=h($start)?>" max="<?=date('Y-m-d')?>" value="<?=h(is_string($item['day'])?$item['day']:'')?>" required>
      </label>
      <label class="field"><?=tx('本次发布数量（条）','Videos in this release')?>
        <input name="publish_units[]" type="number" min="1" max="9999999" step="1" value="<?=h(is_scalar($item['videos'])?$item['videos']:'')?>" required>
      </label>
      <button type="button" class="record-button secondary" data-remove-post><?=tx('移除','Remove')?></button>
    </div>
    <?php
}

function creator_publication_form(array $scope,array $row): void
{
    $items=creator_publication_rows((int)$row['id']);
    $published=$_POST['recovered']??($items?'yes':'no');
    if (is_array($_POST['publish_day']??null)) {
        $items=[];
        foreach ($_POST['publish_day'] as $index=>$date) $items[]=['day'=>$date,'videos'=>$_POST['publish_units'][$index]??''];
    }
    $blank=['day'=>date('Y-m-d'),'videos'=>''];
    ?>
    <section class="record-panel">
      <h2><?=h(tx('登记发布','Log videos').' · '.$row['creator_name'].' · '.tx('第 '.$row['deal_no'].' 次合作','Deal #'.$row['deal_no']))?></h2>
      <p class="record-hint"><?=h(tx('约定 '.$row['agreed_videos'].' 条。按实际发布日期登记，每行只填本次新增数量。','Agreed videos: '.$row['agreed_videos'].'. Record each publication on its actual date. Enter only new videos in each row.'))?></p>
      <form method="post" class="record-form" data-publications data-was-published="<?=$row['videos']?'1':'0'?>">
        <?php creator_action_fields('publication-save',$row); ?>
        <div class="field-grid">
          <?php creator_control('recovered',tx('视频状态','Video status'),'enum',$published,true,['no'=>tx('视频未发布','Unpublished'),'yes'=>tx('已发布','Published')]); ?>
        </div>
        <fieldset class="publication-editor" <?=$published==='yes'?'':'hidden disabled'?>>
          <div data-post-list><?php foreach ($items?:[$blank] as $item) creator_publication_line($item,$row['created_day']); ?></div>
          <template><?php creator_publication_line($blank,$row['created_day']); ?></template>
          <button type="button" class="record-button secondary" data-add-post><?=tx('＋ 追加发布','+ Add publication')?></button>
          <input type="hidden" name="publications_complete" value="1">
        </fieldset>
        <p class="alert" data-post-warning hidden><?=tx('保存为未发布将清除本次合作的发布明细。','Saving as unpublished clears this collaboration’s publication history.')?></p>
        <?php creator_form_buttons('outreach',$scope); ?>
      </form>
    </section>
    <?php
}
