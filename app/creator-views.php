<?php
declare(strict_types=1);

function creator_tiers(): array
{
    return rec_defs()['creators']['fields']['tier']['choices'];
}

function creator_payment_choices(): array
{
    return ['no'=>tx('未付费','Unpaid'),'yes'=>tx('已付费','Paid')];
}

function creator_shipment_choices(): array
{
    return ['no'=>tx('未寄样','Not shipped'),'yes'=>tx('已寄样','Shipped')];
}

function creator_return_choices(): array
{
    return ['no'=>tx('未发布','Not published'),'yes'=>tx('已发布','Published')];
}

function creator_username_title(array $account): string
{
    return $account['platform']==='instagram'
        ? tx('Instagram 用户名','Instagram username')
        : tx('TikTok 用户名','TikTok username');
}

function creator_tabs(string $page,array $scope): void
{
    echo '<nav class="record-tabs" aria-label="'.h(tx('达人运营','Creator operations')).'">';
    echo rec_link('creators',tx('达人私域库','Creator directory'),$scope,$page==='creators'?'active':'');
    echo rec_link('outreach',tx('每日达人数据','Daily creator activity'),$scope,$page==='outreach'?'active':'');
    echo rec_link('creator-videos',tx('达人视频库','Creator video library'));
    echo '</nav>';
}

function creator_status(?string $issue=null): void
{
    if ($issue!==null) {
        echo '<p class="record-panel record-empty">'.h($issue).'</p>';
    } elseif (in_array($_GET['saved']??'',['1','edit','delete'],true)) {
        echo '<p class="record-notice" role="status">'.h($_GET['saved']==='delete'
            ? tx('记录已删除。','Record deleted.') : tx('记录已保存。','Record saved.')).'</p>';
    }
}

function creator_control(string $key,string $label,string $type,mixed $value,bool $required=true,array $choices=[]): void
{
    echo '<div class="field'.($type==='area'?' field-wide':'').'"><label for="f-'.h($key).'">'.h($label).'</label>';
    rec_input($key,['type'=>$type,'required'=>$required,'choices'=>$choices],$value,$choices?:null);
    echo '</div>';
}

function creator_saved_value(string $key,array $row,mixed $default=''): mixed
{
    return $_POST[$key]??$row[$key]??$default;
}

function creator_action_fields(string $action,array $row=[]): void
{
    echo csrf_field(), '<input type="hidden" name="record_action" value="',h($action),'">';
    if ($row) {
        echo '<input type="hidden" name="rid" value="',h($row['id']),'">',
             '<input type="hidden" name="ver" value="',h(isset($_POST['ver'])?rec_unsigned($_POST['ver']):$row['ver']),'">';
    }
}

function creator_form_buttons(string $page,array $scope,?int $delete=null): void
{
    echo '<div class="form-actions"><button type="submit" class="record-button">',h(tx('保存','Save')),'</button>',
        rec_link($page,tx('返回列表','Back to list'),$scope,'record-button secondary');
    if ($delete) echo rec_link($page,tx('删除记录','Delete record'),$scope+['remove'=>$delete],'record-danger');
    echo '</div>';
}

function creator_confirm(string $page,array $scope,array $row,string $action,string $label): void
{
    ?>
    <section class="record-panel"><h2><?=h(tx('删除记录','Delete record'))?></h2>
      <p><?=h($label)?></p>
      <form method="post" class="record-form">
        <?php creator_action_fields($action,$row); ?>
        <div class="form-actions"><button type="submit" class="record-button danger"><?=h(tx('确认删除','Confirm delete'))?></button>
          <?=rec_link($page,tx('取消','Cancel'),$scope+['edit'=>(int)$row['id']],'record-button secondary')?></div>
      </form>
    </section>
    <?php
}

function creator_not_found(string $page,array $scope): void
{
    echo '<section class="record-panel record-empty"><strong>',h(tx('找不到这条记录。','This record could not be found.')),
        '</strong>',rec_link($page,tx('返回列表','Back to list'),$scope),'</section>';
}

function creator_pager(string $page,array $query,int $count,string $key='pg',int $limit=25): array
{
    $last=max(1,(int)ceil($count/$limit));
    $current=min($last,max(1,rec_unsigned($_GET[$key]??'')));
    $markup='<div class="record-pager"><span>'.h(tx($count.' 条记录',$count.($count===1?' record':' records'))).'</span>';
    if ($current>1) $markup.=rec_link($page,tx('上一页','Previous'),$query+[$key=>$current-1]);
    if ($current<$last) $markup.=rec_link($page,tx('下一页','Next'),$query+[$key=>$current+1]);
    return [($current-1)*$limit,$markup.'</div>'];
}

function creator_directory_page(): void
{
    [$scope,$account,$issue]=creator_context('creators');
    if (!$scope) {
        records_page('creators');
        return;
    }
    creator_status($issue);
    if ($issue!==null) return;
    creator_tabs('creators',$scope);
    $edit=rec_unsigned($_GET['edit']??'');
    $remove=rec_unsigned($_GET['remove']??'');
    if ($edit || $remove || ($_GET['mode']??'')==='new') {
        $row=$edit || $remove ? rec_one('SELECT * FROM op_creators WHERE account_id=? AND id=?',[$scope['account'],$edit?:$remove]) : [];
        if (($edit || $remove) && !$row) creator_not_found('creators',$scope);
        elseif ($remove) creator_confirm('creators',$scope,$row,'delete',tx('确认删除达人「'.$row['name'].'」？','Delete the creator “'.$row['name'].'”?'));
        else creator_directory_form($scope,$account,$row);
        return;
    }
    $counts=rec_one("SELECT COUNT(*) total,COALESCE(SUM(tier='standard'),0) standard,COALESCE(SUM(tier='partner'),0) partner
        FROM op_creators WHERE account_id=?",[$scope['account']]);
    [$offset,$pager]=creator_pager('creators',$scope,(int)$counts['total']);
    $rows=rec_all('SELECT id,name,handle,whatsapp,tier,notes FROM op_creators WHERE account_id=? ORDER BY id DESC LIMIT 25 OFFSET ?',
        [$scope['account'],$offset]);
    ?>
    <div class="record-summary">
      <div><span><?=h(tx('已建联达人','Total creators'))?></span><strong><?=(int)$counts['total']?></strong></div>
      <div><span><?=h(tx('普通达人','Standard creators'))?></span><strong><?=(int)$counts['standard']?></strong></div>
      <div><span><?=h(tx('深度合作达人','Close partners'))?></span><strong><?=(int)$counts['partner']?></strong></div>
    </div>
    <section class="record-panel">
      <div class="record-tools"><?=rec_link('creators',tx('＋ 新增达人','+ Add creator'),$scope+['mode'=>'new'],'record-button')?></div>
      <?php if (!$rows): ?>
        <div class="record-empty"><strong><?=h(tx('暂无达人','No creators yet'))?></strong></div>
      <?php else: ?>
        <div class="record-table-wrap"><table class="record-table"><thead><tr>
          <th><?=h(tx('达人名称','Creator name'))?></th><th><?=h(creator_username_title($account))?></th>
          <th><?=h(tx('WhatsApp 号码','WhatsApp number'))?></th><th><?=h(tx('合作类型','Partnership tier'))?></th>
          <th><?=h(tx('备注','Notes'))?></th><th><?=h(tx('操作','Actions'))?></th>
        </tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
          <tr><td><?=h($row['name'])?></td><td><?=h($row['handle']?:'—')?></td><td><?=h($row['whatsapp']?:'—')?></td>
            <td><?=h(creator_tiers()[$row['tier']]??$row['tier'])?></td><td><?=nl2br(h($row['notes']?:'—'),false)?></td>
            <td><div class="row-actions"><?=rec_link('creators',tx('编辑','Edit'),$scope+['edit'=>(int)$row['id']])?>
              <?=rec_link('creators',tx('删除','Delete'),$scope+['remove'=>(int)$row['id']],'record-danger')?></div></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
      <?=$pager?>
    </section>
    <?php
}

function creator_directory_form(array $scope,array $account,array $row): void
{
    $whatsapp=creator_saved_value('whatsapp',$row);
    ?>
    <section class="record-panel"><h2><?=h($row?tx('编辑达人','Edit creator'):tx('新增达人','Add creator'))?></h2>
      <form method="post" class="record-form">
        <?php creator_action_fields($row?'edit':'add',$row); ?>
        <div class="field-grid">
          <?php creator_control('name',tx('达人名称','Creator name'),'text',creator_saved_value('name',$row)); ?>
          <?php creator_control('handle',creator_username_title($account),'text',creator_saved_value('handle',$row),false); ?>
          <div class="field"><label for="f-whatsapp"><?=h(tx('WhatsApp 号码','WhatsApp number'))?></label>
            <input type="tel" id="f-whatsapp" name="whatsapp" maxlength="160" value="<?=h(is_string($whatsapp)?$whatsapp:'')?>"></div>
          <?php creator_control('tier',tx('合作类型','Partnership tier'),'enum',creator_saved_value('tier',$row,'standard'),true,creator_tiers()); ?>
          <?php creator_control('notes',tx('备注','Notes'),'area',creator_saved_value('notes',$row),false); ?>
        </div>
        <?php creator_form_buttons('creators',$scope,$row?(int)$row['id']:null); ?>
      </form>
    </section>
    <?php
}

function creator_daily_source(bool $tiktokDaily): string
{
    $daily=$tiktokDaily
        ? 'SELECT day,connected_creators AS connected FROM op_tiktok_daily_records
            WHERE account_id=(SELECT account_id FROM account_scope) AND connected_creators IS NOT NULL'
        : 'SELECT NULL AS day,NULL AS connected WHERE 0';
    return "WITH account_scope(account_id) AS (VALUES (?)), daily_contacts AS ($daily)
        SELECT day,connected,'daily' AS source FROM daily_contacts
        UNION ALL
        SELECT own.day,own.connected,'contact' FROM op_creator_connections own
        WHERE own.account_id=(SELECT account_id FROM account_scope)
            AND NOT EXISTS (SELECT 1 FROM daily_contacts daily WHERE daily.day=own.day)
        UNION ALL
        SELECT old.day,SUM(old.partnered),'legacy' FROM op_outreach old
        WHERE old.account_id=(SELECT account_id FROM account_scope)
            AND NOT EXISTS (SELECT 1 FROM op_creator_connections own WHERE own.account_id=old.account_id AND own.day=old.day)
            AND NOT EXISTS (SELECT 1 FROM daily_contacts daily WHERE daily.day=old.day)
        GROUP BY old.day";
}

function creator_outreach_page(): void
{
    [$scope,$account,$issue]=creator_context('outreach');
    if (!$scope) {
        records_page('outreach');
        return;
    }
    creator_status($issue);
    if ($issue!==null) return;
    creator_tabs('outreach',$scope);
    $isTiktok=$account['channel_code']==='tiktok';
    if ($isTiktok) {
        require_once __DIR__.'/tiktok-daily.php';
        tiktok_daily_init();
    }
    $mode=$_GET['mode']??'';
    if ($mode==='history') {
        creator_outreach_history($scope);
        return;
    }
    if ($mode==='daily-delete') {
        creator_daily_form($scope,true,$isTiktok);
        return;
    }
    $id=$scope['account'];
    $edit=rec_unsigned($_GET['edit']??'');
    $remove=rec_unsigned($_GET['remove']??'');
    if ($isTiktok && $mode==='creator') {
        $root=rec_unsigned($_GET['deal']??0);
        if (!$root || !creator_deal($id,$root)) creator_not_found('outreach',$scope);
        else creator_deal_list($scope,$root);
        return;
    }
    if ($isTiktok && in_array($mode,['repeat','publish'],true)) {
        $deal=creator_deal($id,rec_unsigned($_GET['deal']??0));
        if (!$deal || ($mode==='publish' && !creator_has_publication_log($deal))) creator_not_found('outreach',$scope);
        elseif ($mode==='repeat') creator_deal_form($scope,$deal,true);
        else creator_publication_form($scope,$deal);
        return;
    }
    if ($edit || $remove) {
        $row=creator_deal($id,$edit?:$remove);
        if (!$row) creator_not_found('outreach',$scope);
        elseif ($remove) creator_confirm('outreach',$scope,$row,'followup-delete',$row['contact_handle']!==null
            ? $row['creator_name'].' · '.$row['created_day'].' · '.tx('确认删除这次合作、对应的发布记录和待报销单？删除首次合作还会扣减当天建联人数。','Delete this collaboration, its publications and pending claim? Removing a first deal reduces that day’s contact count.')
            : tx('确认删除此合作跟进记录？','Delete this collaboration?'));
        elseif ($row['contact_handle']!==null) creator_deal_form($scope,$row,false);
        else creator_followup_form($scope,$account,$row);
        return;
    }
    if ($mode==='new') {
        if (!$isTiktok && ($_GET['type']??'')==='followup') creator_followup_form($scope,$account);
        else creator_daily_form($scope,false,$isTiktok);
        return;
    }
    $day=date('Y-m-d');
    $month=rec_month_bounds();
    $source=creator_daily_source($isTiktok);
    $counts=rec_one("SELECT COALESCE(SUM(CASE WHEN day=? THEN connected END),0) daily,
        COALESCE(SUM(connected),0) monthly FROM ($source) totals WHERE day>=? AND day<?",[$day,$id,...$month]);
    ?>
    <div class="record-summary<?=$isTiktok?' contact-summary':''?>">
      <div><span><?=h(tx('今日建联达人','New contacts today'))?></span><strong><?=(int)$counts['daily']?></strong></div>
      <div><span><?=h(tx('本月建联达人','New contacts this month'))?></span><strong><?=(int)$counts['monthly']?></strong></div>
      <?php if ($isTiktok): ?>
        <?php creator_deal_summary($id,$month); ?>
      <?php endif; ?>
    </div>
    <?php creator_daily_list($scope,$source,$isTiktok); ?>
    <?php if ($isTiktok) creator_deal_list($scope); else creator_followup_list($scope); ?>
    <?php if ($isTiktok) rec_tiktok_daily_detail($scope,'recovered_videos',tx('日报达人发布视频','Daily record creator videos'),tx('发布数量（条）','Videos published')); ?>
    <?php
}

function creator_daily_list(array $scope,string $source,bool $isTiktok): void
{
    $id=$scope['account'];
    $count=(int)rec_scalar("SELECT COUNT(*) FROM ($source) totals",[$id]);
    $limit=$isTiktok?5:25;
    [$offset,$pager]=creator_pager('outreach',$scope,$count,'daily_pg',$limit);
    $days=rec_all("SELECT day,connected,source FROM ($source) totals ORDER BY day DESC LIMIT ? OFFSET ?",[$id,$limit,$offset]);
    $legacy=rec_scalar('SELECT 1 FROM op_outreach WHERE account_id=? LIMIT 1',[$id]);
    ?>
    <section class="record-panel">
      <div class="panel-head"><h2><?=h(tx('每日建联','Daily creator contacts'))?></h2>
        <div class="row-actions">
          <?php if ($isTiktok): ?><a href="#follow-up" class="record-button secondary"><?=tx('查找已合作达人','Find returning creators')?></a><?php endif; ?>
          <?=rec_link('outreach',$isTiktok?tx('登记建联与合作','Log contacts and collaborations'):tx('登记建联人数','Log new contacts'),$scope+['mode'=>'new','type'=>'daily'],'record-button')?>
        </div></div>
      <?php if (!$days): ?>
        <div class="record-empty"><strong><?=h(tx('暂无每日建联记录','No daily contact records yet'))?></strong></div>
      <?php else: ?>
        <div class="record-table-wrap"><table class="record-table"><thead><tr>
          <th><?=h(tx('日期','Date'))?></th><th><?=h(tx('新建联人数','New contacts'))?></th><th><?=h(tx('操作','Actions'))?></th>
        </tr></thead><tbody>
        <?php foreach ($days as $day): ?>
          <tr><td><?=h($day['day'])?></td><td><?=(int)$day['connected']?></td><td><div class="row-actions">
            <?php if ($day['source']==='daily'): ?>
              <?=rec_link('outreach',tx('编辑建联','Edit contacts'),$scope+['mode'=>'new','type'=>'daily','day'=>$day['day']])?>
              <?=rec_link('tiktok-daily',tx('编辑当日日报','Edit daily record'),$scope+['day'=>$day['day']])?>
            <?php elseif ($day['source']==='contact'): ?>
              <?=rec_link('outreach',tx('编辑','Edit'),$scope+['mode'=>'new','type'=>'daily','day'=>$day['day']])?>
              <?=rec_link('outreach',tx('删除','Delete'),$scope+['mode'=>'daily-delete','day'=>$day['day']],'record-danger')?>
            <?php else: ?>
              <?=rec_link('outreach',tx('编辑旧版日报','Edit old reports'),$scope+['mode'=>'history','day'=>$day['day']])?>
            <?php endif; ?>
          </div></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
      <?=$pager?>
      <?php if ($legacy): ?><p class="muted"><?=h(tx('旧版日报中的新建合作数已计入历史建联。','Historical partnership counts are included as contacts.'))?> <?=rec_link('outreach',tx('查看旧版日报','View old reports'),$scope+['mode'=>'history'])?></p><?php endif; ?>
    </section>
    <?php
}

function creator_daily_form(array $scope,bool $remove=false,bool $isTiktok=false): void
{
    $day=$_GET['day']??'';
    $hasDay=is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day);
    if (!$hasDay) $day=date('Y-m-d');
    $row=$hasDay || $isTiktok ? creator_contact_day($scope['account'],$day) : [];
    $daily=$isTiktok?tiktok_daily_find($scope['account'],$day):[];
    $posted=($_POST['record_action']??'')==='daily-save';
    $contactCount=$daily['connected_creators']??$row['connected']??null;
    if ($remove) {
        if (!$row) {
            creator_not_found('outreach',$scope);
            return;
        }
        creator_daily_confirm($scope,$row);
        return;
    }
    $legacy=$row?'':rec_scalar('SELECT SUM(partnered) FROM op_outreach WHERE account_id=? AND day=?',[$scope['account'],$day]);
    $observed=$_POST['observed_day']??$day;
    $version=isset($_POST['observed_ver'])?rec_unsigned($_POST['observed_ver']):(int)($row['ver']??0);
    ?>
    <?php if ($isTiktok && !$remove): ?>
      <form class="record-filter contact-date-picker" method="get">
        <?php foreach (['p'=>'outreach','mode'=>'new','type'=>'daily']+$scope as $key=>$value): ?><input type="hidden" name="<?=h($key)?>" value="<?=h($value)?>"><?php endforeach; ?>
        <label class="field"><?=tx('选择建联日期','Contact date')?><input type="date" required name="day" max="<?=date('Y-m-d')?>" value="<?=h($day)?>"></label>
        <button class="record-button secondary" type="submit"><?=tx('打开这一天','Open date')?></button>
      </form>
    <?php endif; ?>
    <section class="record-panel"><h2><?=h($isTiktok?tx('建联与合作','Contacts and collaborations'):($row?tx('编辑每日建联','Edit daily contacts'):tx('登记建联人数','Log new contacts')))?></h2>
      <?php if ($isTiktok): ?><p class="record-hint"><?=tx('只登记首次建联的达人。已合作过的达人，请在合作跟进中选择「追加合作」。','For new contacts only. For a returning creator, choose Add collaboration in follow-up.')?></p><?php endif; ?>
      <form method="post" class="record-form">
        <?php creator_action_fields('daily-save'); ?>
        <input type="hidden" name="observed_day" value="<?=h(is_string($observed)?$observed:'')?>">
        <input type="hidden" name="observed_ver" value="<?=$version?>">
        <?php if ($isTiktok): ?><input type="hidden" name="observed_daily_ver" value="<?=$posted?rec_unsigned($_POST['observed_daily_ver']??0):(int)($daily['ver']??0)?>"><?php endif; ?>
        <div class="field-grid">
          <?php creator_control('day',tx('日期','Date'),'date',creator_saved_value('day',$row,$day)); ?>
          <?php creator_control('connected',tx('当天新建联人数','New contacts that day'),'count',$_POST['connected']??$contactCount??$legacy??''); ?>
          <?php if ($isTiktok) creator_contact_fields('connected',creator_contact_rows($scope['account'],$day,$posted),rec_rel_options('product',$scope),(int)$contactCount); ?>
        </div>
        <div class="form-actions">
          <button type="submit" class="record-button"><?=h(tx('保存','Save'))?></button>
          <?=rec_link('outreach',tx('返回列表','Back to list'),$scope,'record-button secondary')?>
          <?php if ($row && !isset($daily['connected_creators'])) echo rec_link('outreach',tx('删除记录','Delete record'),$scope+['mode'=>'daily-delete','day'=>$row['day']],'record-danger'); ?>
        </div>
      </form>
    </section>
    <?php
}

function creator_daily_confirm(array $scope,array $row): void
{
    $hasLegacy=rec_scalar('SELECT 1 FROM op_outreach WHERE account_id=? AND day=? LIMIT 1',[$scope['account'],$row['day']]);
    ?>
    <section class="record-panel"><h2><?=h(tx('删除每日建联记录','Delete daily contact record'))?></h2>
      <p><?=h($row['day'].' · '.tx('新建联人数','New contacts').' '.$row['connected'])?></p>
      <?php if (creator_first_deals($scope['account'],$row['day'])): ?><p class="record-hint"><?=tx('将同时删除当天建联生成的首单及其待报销单。','This also removes the initial collaborations and pending claims created with these contacts.')?></p><?php endif; ?>
      <?php if ($hasLegacy): ?><p class="record-hint"><?=h(tx('删除后，当天的旧版日报仍会计入建联人数。','The historical report for this date will count toward contacts after deletion.'))?></p><?php endif; ?>
      <form method="post" class="record-form">
        <?php creator_action_fields('daily-delete'); ?>
        <input type="hidden" name="observed_day" value="<?=h($row['day'])?>">
        <input type="hidden" name="observed_ver" value="<?=h($row['ver'])?>">
        <div class="form-actions"><button type="submit" class="record-button danger"><?=h(tx('确认删除','Confirm delete'))?></button>
          <?=rec_link('outreach',tx('取消','Cancel'),$scope,'record-button secondary')?></div>
      </form>
    </section>
    <?php
}

function creator_followup_list(array $scope): void
{
    $id=$scope['account'];
    $count=(int)rec_scalar('SELECT COUNT(*) FROM op_creator_collaborations WHERE account_id=?',[$id]);
    [$offset,$pager]=creator_pager('outreach',$scope,$count,'follow_pg');
    $sampleNames=creator_sample_product_names_sql('w');
    $rows=rec_all("SELECT w.*,c.name creator_name,$sampleNames AS product_name FROM op_creator_collaborations w
        JOIN op_creators c ON c.id=w.creator_id
        WHERE w.account_id=? ORDER BY w.id DESC LIMIT 25 OFFSET ?",[$id,$offset]);
    ?>
    <section class="record-panel">
      <div class="panel-head"><h2><?=h(tx('合作跟进','Collaboration follow-up'))?></h2>
        <?=rec_link('outreach',tx('＋ 新增合作跟进','+ Add collaboration'),$scope+['mode'=>'new','type'=>'followup'],'record-button')?></div>
      <?php if (!$rows): ?>
        <div class="record-empty"><strong><?=h(tx('暂无合作跟进记录','No collaborations yet'))?></strong></div>
      <?php else: ?>
        <div class="record-table-wrap"><table class="record-table"><thead><tr>
          <?php foreach ([tx('登记日期','Date added'),tx('达人名称','Creator name'),tx('合作费用','Collaboration fee'),tx('寄样产品','Sample product'),
              tx('寄样状态','Sample status'),tx('视频发布日期','Video publication date'),tx('发布数量','Videos published'),tx('操作','Actions')] as $label): ?>
            <th><?=h($label)?></th>
          <?php endforeach; ?>
        </tr></thead><tbody>
        <?php foreach ($rows as $row):
            $currency=$row['fee_currency']??'USD';
            $payment=$row['fee_cents']!==null
                ? rec_cash((int)$row['fee_cents'],$currency==='CNY'?'¥':'$').' '.$currency
                : creator_payment_choices()['no']; ?>
          <tr><td><?=h($row['created_day'])?></td><td><?=h($row['creator_name'])?></td><td><?=h($payment)?></td>
            <td><?=h($row['product_name']??'—')?></td><td><?=h($row['product_id']===null?'—':creator_shipment_choices()[$row['shipped']?'yes':'no'])?></td>
            <td><?=h($row['product_id']===null?'—':($row['recovered_day']??creator_return_choices()['no']))?></td>
            <td><?=h($row['product_id']===null?'—':$row['videos'])?></td><td><div class="row-actions">
            <?=rec_link('outreach',tx('编辑','Edit'),$scope+['edit'=>(int)$row['id']])?>
            <?=rec_link('outreach',tx('删除','Delete'),$scope+['remove'=>(int)$row['id']],'record-danger')?></div></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
      <?=$pager?>
    </section>
    <?php
}

function creator_followup_form(array $scope,array $account,array $row=[]): void
{
    $creators=rec_all('SELECT id,name,handle FROM op_creators WHERE account_id=? ORDER BY name,id',[$scope['account']]);
    $names=[];
    foreach ($creators as $person) $names[(int)$person['id']]=$person['name'].($person['handle']!==''?' · '.$person['handle']:'');
    $products=creator_products($scope,$account);
    $isTiktok=$account['channel_code']==='tiktok';
    $hasLog=$isTiktok && creator_has_publication_log($row);
    $paid=$_POST['paid']??(isset($row['fee_cents'])?'yes':'no');
    $fee=creator_saved_value('fee_cents',[],isset($row['fee_cents'])?number_format($row['fee_cents']/100,2,'.',''):'');
    $currency=creator_saved_value('fee_currency',$row,'USD');
    if (array_key_exists('product_ids_present',$_POST) || array_key_exists('product_ids',$_POST)) {
        $submitted=$_POST['product_ids']??[];
        $selected=is_array($submitted) ? array_map('rec_unsigned',$submitted) : [];
    } elseif (array_key_exists('product_id',$_POST)) {
        $selected=[rec_unsigned($_POST['product_id'])];
    } else {
        $selected=creator_sample_product_ids($row);
    }
    $selectedProducts=array_intersect_key($products,array_fill_keys($selected,true));
    $shipped=$_POST['shipped']??(!empty($row['shipped'])?'yes':'no');
    $published=$_POST['recovered']??(isset($row['recovered_day'])?'yes':'no');
    $showProduct=$selectedProducts!==[];
    $showPublication=$showProduct && $published==='yes';
    $request=$_POST['request_key']??'';
    if (!is_string($request) || !preg_match('/^[a-f0-9]{32}$/D',$request)) $request=bin2hex(random_bytes(16));
    ?>
    <section class="record-panel"><h2><?=h($row?tx('更新合作跟进','Update collaboration'):tx('新增合作跟进','Add collaboration'))?></h2>
      <?php if (!$names): ?>
        <div class="record-empty"><p><?=h(tx('请先在达人私域库添加合作的达人。','Add the creator to the directory first.'))?></p>
          <?=rec_link('creators',tx('新增达人','Add creator'),$scope+['mode'=>'new'],'record-button')?></div>
      <?php else: ?>
        <form method="post" class="record-form">
          <?php creator_action_fields($row?'followup-edit':'followup-add',$row); ?>
          <?php if (!$row): ?><input type="hidden" name="request_key" value="<?=h($request)?>"><?php endif; ?>
          <div class="field-grid">
            <?php creator_control('created_day',tx('合作登记日期','Collaboration date'),'date',creator_saved_value('created_day',$row,date('Y-m-d'))); ?>
            <?php creator_control('creator_id',tx('达人','Creator'),'account',creator_saved_value('creator_id',$row),true,$names); ?>
            <?php if ($isTiktok) creator_control('origin',tx('达人地区','Creator location'),'enum',
                $_POST['origin']??$row['legacy_origin']??'',false,[''=>tx('未指定','Unassigned')]+creator_contact_origins()); ?>
            <?php creator_control('paid',tx('是否付费','Payment'),'enum',$paid,true,
                $isTiktok?['no'=>tx('免费','Free'),'yes'=>tx('付费','Paid')]:creator_payment_choices()); ?>
            <div class="field" data-visible-when="paid=yes" <?=$paid==='yes'?'':'hidden'?>>
              <label for="f-fee_currency"><?=tx('付费币种','Payment currency')?></label>
              <select name="fee_currency" id="f-fee_currency" data-required-when-visible <?=$paid==='yes'?'required':''?>>
                <?php foreach (creator_fee_currencies() as $code=>$label): ?><option value="<?=h($code)?>"<?=$currency===$code?' selected':''?>><?=h($label)?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="field" data-visible-when="paid=yes" <?=$paid==='yes'?'':'hidden'?>>
              <label for="f-fee_cents"><?=tx('付费金额','Payment amount')?></label>
              <input type="number" min="0.01" max="9999999.99" step="0.01" inputmode="decimal"
                name="fee_cents" id="f-fee_cents" value="<?=h(is_scalar($fee)?$fee:'')?>" data-required-when-visible <?=$paid==='yes'?'required':''?>>
            </div>
            <?php if ($isTiktok) creator_payout_fields($paid==='yes',isset($_POST['record_action'])?$_POST:$row); ?>
            <fieldset class="field-wide record-table-wrap" style="margin:0;min-inline-size:0">
              <legend><?=h(tx('寄样产品（可多选）','Sample products (select any)'))?></legend>
              <input type="hidden" name="product_ids_present" value="1">
              <div class="row-actions">
                <?php foreach ($products as $productId=>$label): ?>
                  <label class="row-actions">
                    <input type="checkbox" name="product_ids[]" value="<?=(int)$productId?>"<?=isset($selectedProducts[$productId])?' checked':''?>>
                    <span><?=h($label)?></span>
                  </label>
                <?php endforeach; ?>
              </div>
              <?php if (!$products): ?><small><?=h(tx('商品目录暂无可选商品。','No products in the catalog yet.'))?></small><?php endif; ?>
            </fieldset>
            <div class="field-wide" data-visible-when="product_ids[]!=" <?=$showProduct?'':'hidden'?>>
              <div class="field-grid">
                <?php creator_control('shipped',tx('是否已寄样','Sample shipped'),'enum',$shipped,false,creator_shipment_choices()); ?>
                <?php if ($hasLog): ?>
                  <?php creator_control('agreed_videos',tx('约定视频数量（条）','Agreed videos'),'positive',creator_saved_value('agreed_videos',$row)); ?>
                  <div class="field-wide"><?=rec_link('outreach',tx('登记发布','Log videos'),$scope+['mode'=>'publish','deal'=>$row['id']])?></div>
                <?php else: ?>
                <?php creator_control('recovered',tx('达人是否已发布视频','Has the creator published videos?'),'enum',$published,false,creator_return_choices()); ?>
                <div class="field-wide" data-visible-when="recovered=yes" <?=$showPublication?'':'hidden'?>>
                  <div class="field-grid">
                    <div class="field"><label for="f-recovered_day"><?=h(tx('视频发布日期','Video publication date'))?></label>
                      <?php $dateValue=creator_saved_value('recovered_day',$row,date('Y-m-d')); ?>
                      <input type="date" name="recovered_day" id="f-recovered_day" max="<?=h(date('Y-m-d'))?>" value="<?=h(is_scalar($dateValue)?$dateValue:'')?>"
                        data-required-when-visible <?=$showPublication?'required':''?>></div>
                    <div class="field"><label for="f-videos"><?=h(tx('发布数量','Videos published'))?></label>
                      <?php $countValue=creator_saved_value('videos',$row,''); ?>
                      <input type="number" name="videos" id="f-videos" min="1" max="9999999" step="1" inputmode="numeric"
                        value="<?=h(is_scalar($countValue)?$countValue:'')?>" data-required-when-visible <?=$showPublication?'required':''?>></div>
                  </div>
                </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
          <?php creator_form_buttons('outreach',$scope,$row?(int)$row['id']:null); ?>
        </form>
      <?php endif; ?>
    </section>
    <?php
}

function creator_outreach_history(array $scope): void
{
    $id=$scope['account'];
    $query=$scope+['mode'=>'history'];
    [$where,$params]=rec_filters('outreach');
    $edit=rec_unsigned($_GET['edit']??'');
    $remove=rec_unsigned($_GET['remove']??'');
    $legacy=rec_scoped_def('outreach',$scope);
    if ($remove) { rec_remove('outreach',$legacy,$query,$remove,'outreach',$where,$params,$edit===$remove); return; }
    if ($edit) { rec_form('outreach',$legacy,$query,$edit,'outreach',$where,$params); return; }
    $day=$_GET['day']??'';
    $dateFilter=is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day);
    $filter=' WHERE account_id=?'.($dateFilter?' AND day=?':'');
    $params=$dateFilter ? [$id,$day] : [$id];
    if ($dateFilter) $query['day']=$day;
    $count=(int)rec_scalar('SELECT COUNT(*) FROM op_outreach'.$filter,$params);
    [$offset,$pager]=creator_pager('outreach',$query,$count);
    $rows=rec_all('SELECT id,day,contacted,partnered,videos,paid,notes FROM op_outreach'.$filter.
        ' ORDER BY day DESC,id DESC LIMIT 25 OFFSET ?',[...$params,$offset]);
    $columns=['day','contacted','partnered','videos','paid','notes'];
    ?>
    <section class="record-panel"><div class="panel-head"><h2><?=h(tx('旧版日报','Old daily reports'))?></h2>
      <?=rec_link('outreach',tx('返回每日达人数据','Back to daily creator activity'),$scope,'record-button secondary')?></div>
      <div class="record-table-wrap"><table class="record-table"><thead><tr>
        <?php foreach ($columns as $key): ?><th><?=h(rec_heading($legacy,$key))?></th><?php endforeach; ?><th><?=h(tx('操作','Actions'))?></th>
      </tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
          <tr><?php foreach ($columns as $key): ?><td><?=nl2br(h(rec_display('outreach',$key,$row,$legacy)),false)?></td><?php endforeach; ?>
            <td><div class="row-actions"><?=rec_link('outreach',tx('编辑','Edit'),$query+['edit'=>(int)$row['id']])?>
              <?=rec_link('outreach',tx('删除','Delete'),$query+['remove'=>(int)$row['id']],'record-danger')?></div></td></tr>
        <?php endforeach; ?>
      </tbody></table></div>
      <?=$pager?>
    </section>
    <?php
}
