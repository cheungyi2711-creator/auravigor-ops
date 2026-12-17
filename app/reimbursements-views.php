<?php
declare(strict_types=1);

function reimbursement_page(): void
{
    $filters=reimbursement_scope();
    $channels=reimbursement_channels();
    $shops=reimbursement_shops();
    $query=$filters;
    $page=rec_unsigned($_GET['pg']??'');
    if ($page>1) $query['pg']=$page;
    foreach (['remove','edit'] as $mode) {
        if (!isset($_GET[$mode])) continue;
        $row=reimbursement_find(rec_unsigned($_GET[$mode]));
        if (!$row) {
            http_response_code(404);
            echo '<div class="record-empty"><strong>'.h(tx('找不到这条报销记录。','This reimbursement could not be found.')).'</strong>'.
                rec_link('reimbursements',tx('返回报销台账','Back to reimbursements'),$query).'</div>';
        } elseif (reimbursement_is_linked($row)) {
            reimbursement_source_view($query,$row);
        } elseif ($mode==='remove') {
            reimbursement_delete_view($query,$row);
        } else {
            reimbursement_form_view($query,$channels,$row);
        }
        return;
    }
    if (($_GET['mode']??'')==='new') {
        reimbursement_form_view($query,$channels);
        return;
    }
    $updated=rec_unsigned($_GET['updated']??'');
    $notice=match ($_GET['saved']??'') {
        'add'=>tx('支出已登记为待报销。','Expense recorded as pending.'),
        'edit'=>tx('报销记录已更新。','Reimbursement updated.'),
        'delete'=>tx('报销记录已删除。','Reimbursement deleted.'),
        'status'=>tx('报销状态已更新。','Reimbursement status updated.'),
        'batch'=>tx('已将 '.$updated.' 笔设为已报销。',$updated.($updated===1?' expense marked reimbursed.':' expenses marked reimbursed.')),
        default=>'',
    };
    if ($notice!=='') echo '<p class="record-notice" role="status">'.h($notice).'</p>';
    $scopeLabel=$shops[$filters['account']??0]??$channels[$filters['channel']??-1]??'';
    reimbursement_summary_view(reimbursement_totals($filters),$scopeLabel);
    reimbursement_list_view($filters,$channels,$shops);
}

function reimbursement_status_labels(): array
{
    return ['pending'=>tx('待报销','Pending'),'reimbursed'=>tx('已报销','Reimbursed')];
}

function reimbursement_amount_text(int $cents,string $currency): string
{
    return rec_cash($cents,$currency==='USD'?'$':'¥');
}

function reimbursement_summary_view(array $totals,string $scopeLabel): void
{
    $currencies=array_intersect_key(['CNY'=>tx('人民币','CNY'),'USD'=>tx('美元','USD')],$totals);
    ?>
    <?php if ($scopeLabel!==''): ?><p class="record-hint"><?=h(tx('汇总范围','Totals for').' · '.$scopeLabel)?></p><?php endif; ?>
    <div class="record-summary">
      <?php foreach (reimbursement_status_labels() as $status=>$label): ?>
        <?php foreach ($currencies as $currency=>$unit): ?>
          <div>
            <span><?=h($label.' · '.$unit)?></span>
            <strong><?=h(reimbursement_amount_text((int)($totals[$currency][$status]['amount_cents']??0),$currency))?></strong>
          </div>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </div>
    <?php
}

function reimbursement_list_view(array $filters,array $channels,array $shops): void
{
    $statuses=reimbursement_status_labels();
    $total=reimbursement_count($filters);
    $limit=REIMBURSEMENT_PAGE_SIZE;
    $last=max(1,(int)ceil($total/$limit));
    $page=max(1,min($last,rec_unsigned($_GET['pg']??'')));
    $query=$page>1 ? $filters+['pg'=>$page] : $filters;
    $projectOnly=array_diff_key($query,['account'=>true]);
    $rows=reimbursement_list($filters,$limit,($page-1)*$limit);
    $canBatch=in_array('pending',array_column($rows,'status'),true);
    $checked=($_POST['record_action']??null)==='batch-reimburse' && is_array($_POST['selected']??null) ? $_POST['selected'] : [];
    $tiktokChannel=0;
    foreach (workspace_channels() as $channel) {
        if ($channel['code']==='tiktok') {
            $tiktokChannel=(int)$channel['id'];
            break;
        }
    }
    $selectedProject=$filters['channel']??(isset($filters['account'])?$tiktokChannel:null);
    ?>
    <section class="record-panel">
      <div class="panel-head">
        <h2><?=tx('报销记录','Reimbursement records')?></h2>
        <?=rec_link('reimbursements',tx('登记支出','Record expense'),$projectOnly+['mode'=>'new'],'record-button')?>
      </div>
      <div class="record-tools">
        <form class="record-filter editor-period-filter" method="get">
          <input type="hidden" name="p" value="reimbursements">
          <label class="field"><?=tx('项目','Project')?>
            <select name="channel">
              <option value=""><?=tx('全部项目','All projects')?></option>
              <?php foreach ($channels as $id=>$label): ?>
                <option value="<?=h($id)?>"<?=$selectedProject!==null && (int)$selectedProject===(int)$id?' selected':''?>><?=h($label)?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <?php if ($tiktokChannel && $shops): ?>
            <label class="field" data-visible-when="channel=<?=h($tiktokChannel)?>"<?=(int)$selectedProject===$tiktokChannel?'':' hidden'?>>
              <?=tx('TikTok 店铺','TikTok store')?>
              <select name="account">
                <option value=""><?=tx('全部店铺','All stores')?></option>
                <?php foreach ($shops as $id=>$label): ?>
                  <option value="<?=h($id)?>"<?=(int)($filters['account']??0)===(int)$id?' selected':''?>><?=h($label)?></option>
                <?php endforeach; ?>
              </select>
            </label>
          <?php endif; ?>
          <label class="field"><?=tx('报销状态','Reimbursement status')?>
            <select name="status">
              <option value=""><?=tx('全部状态','All statuses')?></option>
              <?php foreach ($statuses as $status=>$label): ?>
                <option value="<?=h($status)?>"<?=($filters['status']??null)===$status?' selected':''?>><?=h($label)?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="field"><?=tx('货币','Currency')?>
            <select name="currency">
              <option value=""><?=tx('全部货币','All currencies')?></option>
              <?php foreach (reimbursement_currencies() as $code=>$label): ?>
                <option value="<?=h($code)?>"<?=($filters['currency']??null)===$code?' selected':''?>><?=h($label)?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="record-button secondary" type="submit"><?=tx('筛选','Filter')?></button>
          <?php if ($filters) echo rec_link('reimbursements',tx('清除筛选','Clear filters')); ?>
        </form>
        <?php if ($canBatch): ?>
          <form id="reimbursement-batch" class="row-actions" method="post" action="<?=h(rec_url('reimbursements',$query))?>">
            <?=csrf_field()?>
            <input type="hidden" name="record_action" value="batch-reimburse">
            <span class="muted" role="status" data-reimbursement-count="<?=h(tx('已选 {count} 笔','{count} selected'))?>" hidden></span>
            <button type="button" class="record-button secondary" data-reimbursement-clear hidden><?=tx('取消勾选','Clear selection')?></button>
            <button type="submit" class="btn btn-primary"><?=tx('批量标记已报销','Mark selected reimbursed')?></button>
          </form>
        <?php endif; ?>
      </div>
      <?php if (!$rows): ?>
        <div class="record-empty"><strong><?=h($filters?tx('没有符合筛选条件的记录。','No reimbursements match these filters.'):tx('暂无报销记录。','No reimbursements yet.'))?></strong></div>
      <?php else: ?>
        <div class="record-table-wrap">
          <table class="record-table">
            <thead><tr>
              <?php if ($canBatch): ?>
                <th scope="col">
                  <input type="checkbox" form="reimbursement-batch" data-reimbursement-select-all
                         aria-label="<?=h(tx('全选本页待报销记录','Select all pending expenses on this page'))?>"
                         title="<?=h(tx('全选本页待报销记录','Select all pending expenses on this page'))?>" hidden>
                  <?=tx('选择','Select')?>
                </th>
              <?php endif; ?>
              <th scope="col"><?=tx('支出日期','Expense date')?></th>
              <th scope="col" title="<?=h(tx('北京时间','Beijing time'))?>"><?=tx('登记时间','Registered at')?></th>
              <th scope="col"><?=tx('支出名称','Expense name')?></th>
              <th scope="col"><?=tx('项目','Project')?></th>
              <th scope="col"><?=tx('类别','Category')?></th>
              <th scope="col"><?=tx('金额','Amount')?></th>
              <th scope="col"><?=tx('报销状态','Reimbursement status')?></th>
              <th scope="col" title="<?=h(tx('北京时间','Beijing time'))?>"><?=tx('标记报销时间','Marked reimbursed at')?></th>
              <th scope="col"><?=tx('操作','Actions')?></th>
            </tr></thead>
            <tbody>
              <?php foreach ($rows as $row):
                  $reimbursed=$row['status']==='reimbursed';
                  $nextStatus=$reimbursed?'pending':'reimbursed';
                  $shop=$shops[(int)($row['account_id']??0)]??null;
                  $automatic=reimbursement_is_linked($row);
                  $registeredAt=$row['registered_at']??null;
                  $markedAt=$reimbursed?($row['reimbursed_at']??null):null;
                  $paidDay=$row['reimbursed_day']??null;
                  $selection=$row['id'].':'.$row['ver']; ?>
                <tr>
                  <?php if ($canBatch): ?>
                    <td><?php if (!$reimbursed): ?>
                      <input type="checkbox" name="selected[]" value="<?=h($selection)?>" form="reimbursement-batch"
                             data-reimbursement-select-row aria-label="<?=h(tx('选择 ','Select ').$row['title'])?>"<?=in_array($selection,$checked,true)?' checked':''?>>
                    <?php endif; ?></td>
                  <?php endif; ?>
                  <td><?=h($row['day'])?></td>
                  <td>
                    <?php if ($registeredAt): ?>
                      <time datetime="<?=h(str_replace(' ','T',$registeredAt).'+08:00')?>"><?=h($registeredAt)?></time>
                    <?php else: ?>—<?php endif; ?>
                  </td>
                  <td><?=h($row['title'])?></td>
                  <td>
                    <?=h($channels[(int)$row['channel_id']]??'—')?>
                    <?php if ($shop!==null): ?><div class="muted"><?=h($shop)?></div><?php endif; ?>
                  </td>
                  <td><?=h($row['category'])?></td>
                  <td><?=h(reimbursement_amount_text((int)$row['amount_cents'],$row['currency']).' '.$row['currency'])?></td>
                  <td>
                    <span class="record-chip<?=$reimbursed?' done':''?>"><?=h($statuses[$row['status']])?></span>
                    <?php if ($markedAt && $paidDay && substr($markedAt,0,10)!==$paidDay): ?>
                      <div class="muted"><?=tx('报销日期','Reimbursement date')?> <time datetime="<?=h($paidDay)?>"><?=h($paidDay)?></time></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($markedAt): ?>
                      <time datetime="<?=h(str_replace(' ','T',$markedAt).'+08:00')?>"><?=h($markedAt)?></time>
                    <?php elseif ($reimbursed && $paidDay): ?>
                      <span class="muted"><?=tx('原报销日期','Original reimbursement date')?> <time datetime="<?=h($paidDay)?>"><?=h($paidDay)?></time></span>
                    <?php else: ?>—<?php endif; ?>
                  </td>
                  <td>
                    <div class="row-actions">
                      <form method="post" action="<?=h(rec_url('reimbursements',$query))?>">
                        <?=csrf_field()?>
                        <input type="hidden" name="record_action" value="status">
                        <input type="hidden" name="rid" value="<?=h($row['id'])?>">
                        <input type="hidden" name="ver" value="<?=h($row['ver'])?>">
                        <button class="record-button secondary" type="submit" name="status" value="<?=h($nextStatus)?>"><?=h($reimbursed?tx('转为待报销','Move to pending'):tx('标记已报销','Mark reimbursed'))?></button>
                      </form>
                      <?php if ($automatic): ?>
                        <?=reimbursement_source_link($row)?>
                      <?php else: ?>
                        <?=rec_link('reimbursements',tx('编辑','Edit'),$query+['edit'=>$row['id']])?>
                        <?=rec_link('reimbursements',tx('删除','Delete'),$query+['remove'=>$row['id']],'record-danger')?>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <nav class="record-pager" aria-label="<?=tx('报销记录分页','Reimbursement pages')?>">
          <span><?=h(tx('共 '.$total.' 条记录',$total.' records'))?></span>
          <?php if ($page>1) echo rec_link('reimbursements',tx('上一页','Previous'),$filters+['pg'=>$page-1]); ?>
          <?php if ($last>1): ?><span><?=$page?> / <?=$last?></span><?php endif; ?>
          <?php if ($page<$last) echo rec_link('reimbursements',tx('下一页','Next'),$filters+['pg'=>$page+1]); ?>
        </nav>
      <?php endif; ?>
    </section>
    <?php
}

function reimbursement_source_link(array $row): string
{
    if (!empty($row['source_editor_id'])) {
        return rec_link('editors',tx('查看剪辑付款','View editing payment'),[
            'day'=>$row['day'],'payment'=>$row['source_editor_id'],
        ]);
    }
    return rec_link('outreach',tx('查看达人记录','Open creator record'),[
        'channel'=>$row['channel_id'],'account'=>$row['account_id'],'edit'=>$row['source_collaboration_id'],
    ]);
}

function reimbursement_source_view(array $query,array $row): void
{
    $sourceMessage=!empty($row['source_editor_id'])
        ? tx('这笔支出来自剪辑付款。请前往原付款记录修改金额或删除。','This expense comes from an editing payment. Open the source payment to update the amount or delete it.')
        : tx('这笔支出来自达人记录。请前往原记录修改金额或删除。','This expense comes from a creator record. Open the source to update the amount or delete it.');
    ?>
    <section class="record-panel">
      <div class="panel-head"><h2><?=h($row['title'])?></h2></div>
      <p class="record-hint"><?=h($row['status']==='reimbursed'
          ? tx('这笔费用已报销。更正金额或删除前，请先在报销表转回待报销。','This expense was reimbursed. Move it to pending before correcting the amount or deleting it.')
          : $sourceMessage)?></p>
      <div class="row-actions">
        <?=reimbursement_source_link($row)?>
        <?=rec_link('reimbursements',tx('返回报销台账','Back to reimbursements'),$query,'record-button secondary')?>
      </div>
    </section>
    <?php
}

function reimbursement_form_view(array $query,array $channels,array $row=[]): void
{
    $edit=(bool)$row;
    $action=$edit?'edit':'add';
    $posted=($_POST['record_action']??null)===$action;
    $values=[
        'day'=>$row['day']??date('Y-m-d'),
        'channel_id'=>$edit?($row['channel_id']??0):($query['channel']??0),
        'category'=>$row['category']??'',
        'title'=>$row['title']??'',
        'amount_cents'=>$edit?number_format($row['amount_cents']/100,2,'.',''):'',
        'currency'=>$row['currency']??'CNY',
        'status'=>$row['status']??'pending',
        'reimbursed_day'=>$row['reimbursed_day']??'',
    ];
    foreach ($values as $field=>$current) {
        if ($posted && is_string($_POST[$field]??null)) $values[$field]=$_POST[$field];
    }
    $categories=['广告费'=>tx('广告费','Advertising'),'达人合作'=>tx('达人合作','Creator partnerships'),
        '达人视频'=>tx('达人视频','Creator videos'),'包装'=>tx('包装','Packaging'),
        '充值'=>tx('充值','Top-ups'),'其他'=>tx('其他','Other')];
    $request=$posted ? ($_POST['request_key']??'') : '';
    if (!$edit && (!is_string($request) || !preg_match('/^[a-f0-9]{32}$/D',$request))) {
        $request=bin2hex(random_bytes(16));
    }
    $version=$posted ? rec_unsigned($_POST['ver']??'') : ($row['ver']??0);
    $today=date('Y-m-d');
    $url=rec_url('reimbursements',$query+($edit?['edit'=>$row['id']]:['mode'=>'new']));
    ?>
    <section class="record-panel">
      <h2><?=h($edit?tx('编辑报销记录','Edit reimbursement'):tx('登记支出','Record expense'))?></h2>
      <?php if (!$edit): ?><p class="record-hint"><?=tx('新登记的支出默认为待报销。','New expenses start as pending.')?></p><?php endif; ?>
      <form class="record-form" method="post" action="<?=h($url)?>">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="<?=h($action)?>">
        <?php if ($edit): ?>
          <input type="hidden" name="rid" value="<?=h($row['id'])?>">
          <input type="hidden" name="ver" value="<?=h($version)?>">
        <?php else: ?>
          <input type="hidden" name="request_key" value="<?=h($request)?>">
        <?php endif; ?>
        <div class="field-grid">
          <label class="field"><?=tx('支出日期','Expense date')?>
            <input name="day" type="date" min="1900-01-01" max="<?=h($today)?>" value="<?=h($values['day'])?>" required>
          </label>
          <label class="field"><?=tx('项目','Project')?>
            <select name="channel_id" required>
              <?php foreach ($channels as $id=>$label): ?>
                <option value="<?=h($id)?>"<?=(string)$values['channel_id']===(string)$id?' selected':''?>><?=h($label)?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="field"><?=tx('类别','Category')?>
            <input name="category" type="text" list="reimbursement-categories" maxlength="160" value="<?=h($values['category'])?>" required>
            <datalist id="reimbursement-categories">
              <?php foreach ($categories as $name=>$label): ?><option value="<?=h($name)?>" label="<?=h($label)?>"></option><?php endforeach; ?>
            </datalist>
          </label>
          <label class="field"><?=tx('支出名称','Expense name')?>
            <input name="title" type="text" maxlength="160" value="<?=h($values['title'])?>" required>
          </label>
          <label class="field"><?=tx('金额','Amount')?>
            <input name="amount_cents" type="text" inputmode="decimal" pattern="(?!0{1,7}(?:\.0{1,2})?$)[0-9]{1,7}(?:\.[0-9]{1,2})?"
                   title="<?=h(tx('请输入大于 0 的金额，最多两位小数','Enter an amount greater than zero with up to two decimal places'))?>"
                   value="<?=h($values['amount_cents'])?>" required>
          </label>
          <label class="field"><?=tx('币种','Currency')?>
            <select name="currency" required>
              <?php foreach (reimbursement_currencies() as $code=>$label): ?>
                <option value="<?=h($code)?>"<?=$values['currency']===$code?' selected':''?>><?=h($label)?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <?php if ($edit): ?>
            <label class="field"><?=tx('报销状态','Reimbursement status')?>
              <select name="status" required>
                <?php foreach (reimbursement_status_labels() as $status=>$label): ?>
                  <option value="<?=h($status)?>"<?=$values['status']===$status?' selected':''?>><?=h($label)?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="field" data-visible-when="status=reimbursed"<?=$values['status']==='reimbursed'?'':' hidden'?>>
              <?=tx('报销日期','Reimbursement date')?>
              <input name="reimbursed_day" type="date" min="1900-01-01" max="<?=h($today)?>" value="<?=h($values['reimbursed_day'])?>">
              <small><?=tx('可指定实际报销日期，系统另记标记时间。','You can choose the reimbursement date. Marking time is recorded separately.')?></small>
            </label>
          <?php endif; ?>
        </div>
        <div class="row-actions">
          <button class="record-button" type="submit"><?=tx('保存','Save')?></button>
          <?=rec_link('reimbursements',tx('取消','Cancel'),$query,'record-button secondary')?>
        </div>
      </form>
    </section>
    <?php
}

function reimbursement_delete_view(array $query,array $row): void
{
    ?>
    <section class="record-panel">
      <h2><?=tx('删除报销记录','Delete reimbursement')?></h2>
      <p><?=h($row['day'].' · '.$row['title'].' · '.reimbursement_amount_text((int)$row['amount_cents'],$row['currency']).' '.$row['currency'])?></p>
      <form class="record-form" method="post" action="<?=h(rec_url('reimbursements',$query+['remove'=>$row['id']]))?>">
        <?=csrf_field()?>
        <input type="hidden" name="record_action" value="delete">
        <input type="hidden" name="rid" value="<?=h($row['id'])?>">
        <input type="hidden" name="ver" value="<?=h($row['ver'])?>">
        <div class="row-actions">
          <button type="submit" class="record-button danger"><?=tx('确认删除','Confirm deletion')?></button>
          <?=rec_link('reimbursements',tx('取消','Cancel'),$query,'record-button secondary')?>
        </div>
      </form>
    </section>
    <?php
}
