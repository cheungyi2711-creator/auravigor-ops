<?php
declare(strict_types=1);

function rec_heading(array $def,string $key): string
{
    if ($key==='start_date') return tx('计划日期','Plan dates');
    return $def['fields'][$key]['label'] ?? match ($key) {
        'plan_ownership'=>tx('计划归属','Plan ownership'),
        'account_count'=>tx('账号数','Accounts'), 'sku_count'=>tx('货品数','Items'),
        'total_cents'=>isset($def['fields']['advance_cents'])
            ? tx('刷单费用（RMB）','Order fees (RMB)')
            : tx('总佣金（RMB）','Total commission (RMB)'), default=>'',
    };
}

function rec_display(string $page,string $key,array $row,array $def): string
{
    if ($page==='plans' && $key==='plan_ownership') {
        return !empty($row['is_tiktok_shared']) ? tx('两店共同计划','Shared plan') : tx('单店计划','Store-only plan');
    }
    $v=$row[$key]??null; $t=$def['fields'][$key]['type']??'';
    if ($page==='plans' && (($key==='reason' && $row['status']!=='missed') || ($key==='completed_note' && $row['status']!=='done'))) return '—';
    if ($v===null || $v==='') return '—';
    if ($key==='name' && $page==='channels') return rec_channel_name($v,$row['code']);
    if ($key==='name' && $page==='warehouses') return rec_warehouse_name($v);
    if ($key==='channel_id') return rec_channel_name($row['channel_name'],$row['channel_code']);
    if ($key==='account_id') return $row['account_name'];
    if ($key==='warehouse_id') return rec_warehouse_name($row['warehouse_name']);
    if ($key==='product_id') return $row['account_name'].' · '.$row['product_name'];
    if ($t==='enum') return $def['fields'][$key]['choices'][$v]??(string)$v;
    if ($t==='money' || $t==='amount' || $key==='total_cents') {
        $symbol=$page==='orders' && in_array($key,['unit_cents','total_cents','recovered_cents'],true) ? '¥' : '$';
        return rec_cash((int)$v,$symbol);
    }
    if ($key==='start_date' && $page==='plans') return rec_plan_range($row['period'],rec_plan_last_period($row));
    if ($key==='day' && ($row['period']??null)==='month') return substr($v,0,7);
    if ($key==='day' && $page==='sales' && $row['period']==='week') {
        return $v.'–'.(new DateTimeImmutable($v))->modify('+6 days')->format('Y-m-d');
    }
    return (string)$v;
}

function rec_tabs(string $page,array $query): void
{
    $channel=$query['channel']??null;
    $base=array_intersect_key($query,['channel'=>true,'account'=>true,'legacy'=>true]);
    $groups=match ($page) {
        'plans'=>[], 'creators','outreach'=>['creators','outreach'],
        'sales','products'=>['sales','products'],'warehouses','inventory'=>['inventory','warehouses'],
        'channels','accounts'=>['accounts','channels'],default=>[],
    };
    if (isset($query['legacy'])) $groups=[];
    if ($groups || $page==='plans') {
        echo '<nav class="record-tabs" aria-label="'.h(tx('相关页面','Related views')).'">';
        if ($page==='plans') {
            $views = [
                [tx('全部','All'),[]],
                [tx('本周','This week'),['period'=>'week','scope'=>'current']],
                [tx('本月','This month'),['period'=>'month','scope'=>'current']],
                [tx('所有周计划','All weekly plans'),['period'=>'week']],
                [tx('所有月计划','All monthly plans'),['period'=>'month']],
            ];
            $view = array_intersect_key($query,['period'=>true,'scope'=>true]);
            foreach ($views as [$label,$filters]) echo rec_link('plans',$label,$base+$filters,$view===$filters?'active':'');
        } else {
            $defs=rec_defs();
            foreach ($groups as $g) echo rec_link($g,$defs[$g]['title'],$g==='channels'?[]:$base,$g===$page?'active':'');
        }
        echo '</nav>';
    }
    if ($channel && $page==='accounts') {
        $row=rec_one('SELECT name,code FROM op_channels WHERE id=?',[$channel]);
        if ($row) {
            echo '<section class="record-panel record-context"><h2>'.h(rec_channel_name($row['name'],$row['code'])).'</h2><div class="record-tabs">';
            $accounts=rec_all('SELECT id,name,subtype FROM op_accounts WHERE channel_id=? ORDER BY id LIMIT 20',[$channel]);
            foreach ($accounts as $a) echo rec_link('accounts',$a['name'].($a['subtype'] ? ' · '.$a['subtype'] : ''),$base+['edit'=>$a['id']],'record-chip');
            echo '</div></section>';
        }
    }
}

function rec_summary(string $page, string $where,array $params,string $from,bool $orderAdvances=false,int $dailyAccount=0): void
{
    $cells=[];
    $month=rec_month_bounds();
    $and=$where===''?' WHERE ':' AND ';
    if ($page==='ads') {
        $today=date('Y-m-d');
        if ($dailyAccount) {
            $todayCents=tiktok_daily_total($dailyAccount,'ad_topup_cents',[$today,date('Y-m-d',strtotime('tomorrow'))]);
            $monthCents=tiktok_daily_total($dailyAccount,'ad_topup_cents',$month);
        } else {
            $select="SELECT COALESCE(SUM(r.amount_cents),0) FROM $from $where $and ";
            $todayCents=(int)rec_scalar($select.'r.day=?',[...$params,$today]);
            $monthCents=(int)rec_scalar($select.'r.day>=? AND r.day<?',[...$params,...$month]);
        }
        $cells=[tx('今日充值','Top-ups today')=>rec_cash($todayCents),tx('本月充值','Top-ups this month')=>rec_cash($monthCents)];
    } elseif ($page==='creators') {
        $counts=rec_one("SELECT COUNT(*) total, COALESCE(SUM(r.tier='standard'),0) standard, COALESCE(SUM(r.tier='partner'),0) partner FROM $from $where",$params);
        $cells=[tx('已建联达人','Total creators')=>$counts['total'],tx('普通达人','Standard creators')=>$counts['standard'],tx('深度合作达人','Close partners')=>$counts['partner']];
    } elseif ($page==='inventory') {
        $s=rec_one("SELECT COALESCE(SUM(r.on_hand),0) stock,COALESCE(SUM(r.in_transit),0) transit,COALESCE(SUM(r.planned),0) planned FROM $from $where",$params);
        $cells=[tx('在库总数','On hand')=>$s['stock'],tx('在途总数','In transit')=>$s['transit'],tx('待备货数','Planned stock')=>$s['planned']];
    } elseif ($page==='sales' && $dailyAccount) {
        $today=[date('Y-m-d'),date('Y-m-d',strtotime('tomorrow'))];
        $cells=[
            tx('今日销量（件）','Units sold today')=>tiktok_daily_total($dailyAccount,'sales_units',$today),
            tx('本月销量（件）','Units sold this month')=>tiktok_daily_total($dailyAccount,'sales_units',$month,true),
        ];
    } elseif ($page==='sales' && isset($_GET['account'])) {
        $n=rec_scalar("SELECT COALESCE(SUM(r.units),0) FROM $from $where $and r.day>=? AND r.day<?
            AND (r.period<>'week' OR date(r.day,'+6 days')<?)",[...$params,...$month,$month[1]]);
        $cells=[tx('本月销量（件）','Units sold this month')=>$n];
    } elseif ($page==='channel_sales') {
        $n=rec_scalar("SELECT COALESCE(SUM(r.amount_cents),0) FROM $from $where $and r.day>=? AND r.day<?",[...$params,...$month]);
        $cells=[tx('本月销售额（USD）','Sales revenue this month (USD)')=>rec_cash((int)$n)];
    } elseif ($page==='orders') {
        $today=date('Y-m-d');
        $advance=$orderAdvances ? ',COALESCE(SUM(CASE WHEN r.day=? THEN r.advance_cents END),0) today_advance' : '';
        $dates=$orderAdvances ? [$today,$today,$today] : [$today,$today];
        $r=rec_one("SELECT COALESCE(SUM(r.units),0) qty, COALESCE(SUM(r.units*r.unit_cents),0) cents,
            COALESCE(SUM(CASE WHEN r.day=? THEN r.units END),0) today_qty,
            COALESCE(SUM(CASE WHEN r.day=? THEN r.units*r.unit_cents END),0) today_cents $advance
            FROM $from $where $and r.day>=? AND r.day<?",[...$dates,...$params,...$month]);
        if ($dailyAccount) {
            $r['today_qty']=tiktok_daily_total($dailyAccount,'commission_orders',[$today,date('Y-m-d',strtotime('tomorrow'))]);
            $r['qty']=tiktok_daily_total($dailyAccount,'commission_orders',$month);
        }
        if ($orderAdvances) {
            $recovered=rec_scalar("SELECT COALESCE(SUM(r.recovered_cents),0) FROM $from $where",$params);
            $cells=[
                tx('今日刷单数','Commission orders today')=>$r['today_qty'],
                tx('今日刷单费用','Order fees today')=>rec_cash((int)$r['today_cents'],'¥'),
                tx('今日垫资费用','Advances today')=>rec_cash((int)$r['today_advance']),
                tx('本月刷单数','Commission orders this month')=>$r['qty'],
                tx('本月刷单费用','Order fees this month')=>rec_cash((int)$r['cents'],'¥'),
                tx('已收回垫资款','Total advances recovered')=>rec_cash((int)$recovered,'¥'),
            ];
        } else {
            $cells=[
                tx('今日订单数','Orders today')=>$r['today_qty'], tx('今日佣金','Commission today')=>rec_cash((int)$r['today_cents'],'¥'),
                tx('本月订单数','Orders this month')=>$r['qty'], tx('本月佣金','Commission this month')=>rec_cash((int)$r['cents'],'¥'),
            ];
        }
    } elseif ($page==='outreach' && isset($_GET['account'])) {
        $r=rec_one("SELECT COALESCE(SUM(r.contacted),0) contacted,COALESCE(SUM(r.partnered),0) partnered,COALESCE(SUM(r.videos),0) videos FROM $from $where $and r.day>=? AND r.day<?",[...$params,...$month]);
        $cells=[tx('本月寻找达人','Contacted this month')=>$r['contacted'],tx('本月新建合作','New partners this month')=>$r['partnered']];
        if (!rec_scalar("SELECT 1 FROM op_accounts WHERE id=? AND platform='instagram'",[rec_unsigned($_GET['account'])])) {
            $cells[tx('本月达人发布视频','Creator videos published this month')]=$r['videos'];
        }
    }
    if ($cells) {
        echo '<div class="record-summary'.($orderAdvances?' order-summary':'').'">';
        foreach ($cells as $label=>$value) echo '<div><span>'.h($label).'</span><strong>'.h($value).'</strong></div>';
        echo '</div>';
    }
}

function rec_tiktok_daily_detail(array $scope,string $metric,string $title,string $valueLabel,bool $formatUsd=false): void
{
    $rows=tiktok_daily_metric_list((int)$scope['account'],$metric);
    if (!$rows) return;
    ?>
    <section class="record-panel">
      <div class="panel-head"><h2><?=h($title)?></h2></div>
      <?php if ($metric==='ad_topup_cents'): ?>
        <p class="record-hint"><?=h(tx('当天填了日报充值金额时，合计以日报金额为准。原充值明细可在下方查看。','Totals use the top-up amount entered in the daily record for that date. Original top-up details are shown below.'))?></p>
      <?php endif; ?>
      <div class="record-table-wrap"><table class="record-table"><thead><tr>
        <th scope="col"><?=h(tx('日期','Date'))?></th><th scope="col"><?=h($valueLabel)?></th><th scope="col"><?=h(tx('操作','Actions'))?></th>
      </tr></thead><tbody>
      <?php foreach ($rows as $row): ?>
        <tr><td><?=h($row['day'])?></td><td><?=h($formatUsd?rec_cash((int)$row['value']):$row['value'])?></td>
          <td><?=rec_link('tiktok-daily',tx('编辑当日日报','Edit daily record'),$scope+['day'=>$row['day']])?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    </section>
    <?php
}

function rec_tiktok_daily_sales_detail(array $scope): void
{
    $rows=array_filter(tiktok_daily_history($scope['account'],25),static fn(array $row): bool =>
        $row['sales_units']!==null || $row['sales_amount_cents']!==null || $row['refund_total_cents']!==null);
    if (!$rows) return;
    ?>
    <section class="record-panel">
      <div class="panel-head"><h2><?=tx('日报销售与退款','Daily sales and refunds')?></h2></div>
      <div class="record-table-wrap"><table class="record-table">
        <thead><tr>
          <?php foreach ([tx('日期','Date'),tx('销量（件）','Units sold'),tx('销售额（USD）','Sales (USD)'),
              tx('退款金额（USD）','Refunds (USD)'),tx('操作','Actions')] as $label): ?>
            <th scope="col"><?=h($label)?></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr><td><?=h($row['day'])?></td><td><?=h($row['sales_units']??'—')?></td>
              <td><?=h($row['sales_amount_cents']===null?'—':rec_cash((int)$row['sales_amount_cents']))?></td>
              <td><?=h($row['refund_total_cents']===null?'—':rec_cash((int)$row['refund_total_cents']))?></td>
              <td><?=rec_link('tiktok-daily',tx('查看当日日报','Open daily record'),$scope+['day'=>$row['day']])?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
    <?php
}

function rec_filter_controls(string $page,array $query): void
{
    if (isset($query['legacy'])) return;
    if (isset($query['channel']) && in_array($page,['plans','creators','outreach','sales','orders','ads','products'],true)) return;
    $filters=match ($page) {
        'accounts','plans'=>['channel'=>['channel',tx('全部板块','All business areas')]],
        'inventory'=>['warehouse'=>['warehouse',tx('全部海外仓','All warehouses')]],
        'products','sales','orders'=>['account'=>['shop',tx('全部店铺','All stores')]],
        'outreach','creators'=>['account'=>['creator_account',tx('全部账号','All accounts')]],
        'ads'=>['account'=>['account',tx('全部账号','All accounts')]], default=>[],
    };
    if (isset($query['channel']) && !isset($filters['channel'])) $filters=['channel'=>['channel',tx('全部板块','All business areas')]]+$filters;
    if (!$filters) return;
    echo '<form class="record-filter" method="get"><input type="hidden" name="p" value="'.h($page).'">';
    if (isset($query['period'])) echo '<input type="hidden" name="period" value="'.h($query['period']).'">';
    if (isset($query['scope'])) echo '<input type="hidden" name="scope" value="current">';
    foreach ($filters as $param=>[$t,$label]) {
        echo '<select aria-label="'.h($label).'" name="'.h($param).'"><option value="">'.h($label).'</option>';
        foreach (rec_rel_options($t) as $k=>$v) echo '<option value="'.h($k).'"'.((string)$k===(string)($query[$param]??'')?' selected':'').'>'.h($v).'</option>';
        echo '</select>';
    }
    echo '<button class="record-button secondary" type="submit">'.h(tx('筛选','Filter')).'</button></form>';
}

function rec_table(string $page,array $def,array $rows,array $query): void
{
    $cols=$def['cols'];
    echo '<div class="record-table-wrap"><table class="record-table"><thead><tr>';
    foreach ($cols as $k) echo '<th scope="col">'.h(rec_heading($def,$k)).'</th>';
    echo '<th scope="col">'.h(tx('操作','Actions')).'</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($cols as $k) {
            $display=rec_display($page,$k,$row,$def);
            echo '<td>';
            if ($page==='channels' && $k==='name') echo rec_link('accounts',$display,['channel'=>(int)$row['id']]);
            elseif ($page==='warehouses' && $k==='name') echo rec_link('inventory',$display,['warehouse'=>(int)$row['id']]);
            elseif ($k==='plan_ownership') echo '<span class="record-chip">'.h($display).'</span>';
            elseif (in_array($k,['status','tier','kind','paid','period'],true)) echo '<span class="record-chip '.h((string)$row[$k]).'">'.h($display).'</span>';
            else echo nl2br(h($display),false);
            if ($page==='plans' && $k==='start_date' && rec_plan_last_period($row)!==$row['start_date']) {
                echo '<br><small class="muted">'.h(tx('原计划 ','Originally ').rec_plan_range($row['period'],$row['start_date'])).'</small>';
            }
            echo '</td>';
        }
        echo '<td><div class="row-actions">'.rec_link($page,tx('编辑','Edit'),$query+['edit'=>$row['id']]).
            rec_link($page,tx('删除','Delete'),$query+['remove'=>$row['id']],'record-danger').'</div></td></tr>';
        if ($page==='plans') {
            echo '<tr class="plan-content-row"><td colspan="'.(count($cols)+1).'"><b>'.
                h(tx('计划内容','Plan details')).'</b><div class="plan-content">'.h($row['title']).'</div></td></tr>';
        }
    }
    echo '</tbody></table></div>';
}

function rec_input(string $key,array $f,mixed $value,?array $options=null): void
{
    $t=$f['type'];
    $val=is_scalar($value)?(string)$value:'';
    $attr=' id="f-'.h($key).'" name="'.h($key).'"'.($f['required'] ? ' required':'');
    if ($t==='enum' || rec_is_rel($t)) {
        $choices=$t==='enum' ? $f['choices'] : ($options ?? rec_rel_options($t));
        echo '<select'.$attr.'>';
        if ($t!=='enum') echo '<option value="">'.h($f['required']?tx('请选择','Select an option'):tx('未指定','Unassigned')).'</option>';
        foreach ($choices as $id=>$label) echo '<option value="'.h($id).'"'.((string)$id===$val?' selected':'').'>'.h($label).'</option>';
        echo '</select>';
    } elseif ($t==='area') {
        echo '<textarea'.$attr.' rows="'.($f['rows']??3).'" maxlength="'.($f['max_length']??2000).'">'.h($val).'</textarea>';
    } elseif (in_array($t,['positive','count','money','amount'],true)) {
        $money=in_array($t,['money','amount'],true);
        $min=match ($t) {'positive'=>'1','amount'=>'0.01',default=>'0'};
        echo '<input'.$attr.' type="number" inputmode="'.($money?'decimal':'numeric').'" min="'.$min.'" max="'.($money?'9999999.99':'9999999').'" step="'.($money?'0.01':'1').'" value="'.h($val).'">';
    } elseif ($t==='date') {
        echo '<input'.$attr.' type="date" min="1900-01-01" max="2199-12-31" value="'.h($val).'">';
    } else {
        echo '<input'.$attr.' type="text" maxlength="160" value="'.h($val).'">';
    }
}

function rec_form(string $page,array $def,array $query,int $edit,string $storage,string $where,array $params): void
{
    $existing=$edit ? rec_scope_record($storage,$edit,$where,$params) : [];
    echo '<section class="record-panel">';
    if ($edit && !$existing) {
        echo '<div class="record-empty">'.h(tx('记录已不存在。','This record no longer exists.')).' '.rec_link($page,tx('返回列表','Back to list'),$query).'</div></section>';
        return;
    }
    $heading=($edit ? tx('编辑','Edit ') : tx('新增','Add ')).$def['singular'];
    echo '<h2>'.h($heading).'</h2>';
    $products = null;
    if ($storage==='sales') {
        $products=rec_rel_options('product',$query);
        if (!$products) {
            echo '<div class="record-empty"><p>'.h(tx('请先添加店铺商品，随后即可录入销量。','Add a store product before recording sales.')).'</p>'.rec_link('products',tx('添加店铺商品','Add a store product'),$query+['mode'=>'new'],'record-button').'</div></section>';
            return;
        }
    }
    if (in_array($storage,['sales','channel_sales'],true)) {
        $hint=match (true) {
            $storage==='channel_sales' => tx('月报可选当月任意一天。同一归属同月使用一种统计粒度。','For monthly totals, select any date in the month. Use one reporting frequency per store or business area per month.'),
            isset($def['fields']['amount_cents']) => tx('按周或按月录入时，可选周期内任意一天。周按周一至周日计算。同一商品的记录期间不能重叠。','For weekly or monthly totals, select any date in the period. Weeks run Monday through Sunday. Use non-overlapping sales periods for each product.'),
            default => tx('月报可选当月任意一天。同一商品同月使用一种统计粒度。','For monthly totals, select any date in the month. Use one reporting frequency per product per month.'),
        };
        echo '<p class="record-hint">'.h($hint).'</p>';
    }
    if ($page==='plans') echo '<p class="record-hint">'.h(tx(
        '进行中的计划会自动结转到下一周或下个月。标记「已完成」或「未完成」后停止结转。',
        'In-progress plans carry forward to the next week or month. Mark a plan Completed or Unfinished to stop it from carrying forward.'
    )).'</p>';
    if ($page==='plans' && in_array('plan_ownership',$def['cols'],true)) {
        echo '<p class="record-hint">'.h(tx(
            '两个 TikTok 店铺共用这条计划。任一店铺更新内容或状态，两店同步。',
            'Both TikTok stores share this plan. Updates from either store appear in both.'
        )).'</p>';
    }
    if (isset($def['fields']['advance_cents'])) {
        echo '<p class="record-hint">'.h(tx('垫资金额按整笔填美元。分次收回时，填写这笔记录累计收到的人民币金额。','Enter the full advance in USD. For partial repayments, enter the total recovered in RMB for this record.')).'</p>';
    }
    echo '<form class="record-form" method="post">'.csrf_field().'<input type="hidden" name="record_action" value="'.($edit?'edit':'add').'">';
    if ($edit) {
        $ver=($_POST['record_action']??null)==='edit' ? rec_unsigned($_POST['ver']??'') : $existing['ver'];
        echo '<input type="hidden" name="rid" value="'.$edit.'"><input type="hidden" name="ver" value="'.h($ver).'">';
    }
    $defaults=['channel_id'=>$query['channel']??'', 'warehouse_id'=>$query['warehouse']??'', 'account_id'=>$query['account']??''];
    if ($page==='plans') {
        if (isset($query['period'])) $defaults['period']=$query['period'];
    }
    $currentStatus=$_POST['status']??$existing['status']??'open';
    $assignShop=$edit && isset($query['channel'],$query['legacy']);
    echo '<div class="field-grid">';
    foreach ($def['fields'] as $key=>$f) {
        if ($page==='plans' && !$edit && in_array($key,['status','reason','completed_note'],true)) continue;
        $options=null;
        if (isset($query['channel']) && $page!=='accounts') {
            if ($key==='channel_id' || ($key==='account_id' && !$assignShop)) continue;
            if ($key==='account_id') {
                $f['required']=true;
                $options=rec_rel_options('shop',['channel'=>$query['channel']]);
            }
        }
        $t=$f['type'];
        if (isset($_POST[$key])) $value=$_POST[$key];
        elseif ($edit) {
            $value=$existing[$key]??'';
            if ($key==='name' && $page==='warehouses') $value=rec_warehouse_name($value);
            if ($key==='name' && $page==='channels') $value=rec_channel_name($value,$existing['code']);
            if ($value!==null && in_array($t,['amount','money'],true)) $value=number_format($value/100,2,'.','');
        } else {
            $value=$defaults[$key]??match ($t) {'date'=>date('Y-m-d'),'count'=>0,default=>''};
        }
        $condition=$page==='plans' ? match ($key) {'reason'=>'missed','completed_note'=>'done',default=>null} : null;
        echo '<div class="field'.($t==='area'?' field-wide':'').'"';
        if ($condition!==null) {
            echo ' data-visible-when="status='.$condition.'"'.($condition!==$currentStatus?' hidden':'');
        }
        echo '><label for="f-'.h($key).'">'.h($f['label']);
        if (!$f['required']) echo ' <small>'.h(tx('选填','Optional')).'</small>';
        echo '</label>';
        rec_input($key,$f,$value,$key==='product_id' ? $products : $options);
        echo '</div>';
    }
    echo '</div><div class="row-actions"><button class="record-button" type="submit">'.h(tx('保存','Save')).'</button>';
    echo rec_link($page,tx('返回列表','Back to list'),$query,'record-button secondary');
    if ($edit) echo rec_link($page,tx('删除记录','Delete record'),$query+['edit'=>$edit,'remove'=>$edit],'record-danger');
    echo '</div></form></section>';
}

function rec_remove(string $page,array $def,array $query,int $id,string $storage,string $where,array $params,bool $fromEdit): void
{
    $row=rec_scope_record($storage,$id,$where,$params);
    echo '<section class="record-panel"><h2>'.h(tx('删除记录','Delete record')).'</h2>';
    if (!$row) {
        echo '<p>'.h(tx('记录已不存在。','This record no longer exists.')).'</p>'.rec_link($page,tx('返回列表','Back to list'),$query).'</section>';
        return;
    }
    $label=$row['title']??$row['name']??$row['day']??'';
    $confirm=$page==='plans' && !empty($row['is_tiktok_shared'])
        ? tx('确认从两个店铺删除这条共同计划','Delete this shared plan from both stores')
        : tx('确认删除这条','Permanently delete this ').$def['singular'];
    echo '<p>'.h($confirm.($label!==''?' · '.$label:'').tx('？','?')).'</p>';
    $cancelQuery=$fromEdit ? $query+['edit'=>$id] : $query;
    echo '<form method="post" class="row-actions">'.csrf_field().'<input type="hidden" name="record_action" value="delete"><input type="hidden" name="rid" value="'.$id.'"><input type="hidden" name="ver" value="'.h($row['ver']).'"><button type="submit" class="record-button danger">'.h(tx('确认删除','Confirm deletion')).'</button>'.rec_link($page,tx('取消','Cancel'),$cancelQuery,'record-button secondary').'</form></section>';
}

function rec_legacy_links(): void
{
    $links=[];
    foreach (['ads','plans','creators','outreach','sales'] as $page) {
        [, $from]=rec_query($page);
        if (rec_scalar("SELECT 1 FROM $from WHERE ".rec_legacy_condition($page).' LIMIT 1')) {
            $label=$page==='sales' ? tx('历史商品销量','Historical unit sales') : rec_defs()[$page]['title'];
            $links[]=rec_link($page,$label,['legacy'=>'1']);
        }
    }
    if (!$links) return;
    echo '<section class="record-panel record-context"><h2>'.h(tx('旧版记录','Legacy records')).'</h2><p>'.
        h(tx('可以给未归属的旧记录补选板块或账号。旧商品销量保留原口径。','Assign a business area or account to unassigned records. Historical unit sales keep their original units.')).
        '</p><nav class="record-tabs">'.implode('', $links).'</nav></section>';
}

function records_page(string $page): void
{
    records_init();
    $scope=rec_scope($page);
    $issue=rec_scope_issue($page,$scope,($_GET['legacy']??'')==='1');
    if ($issue!=='') {
        echo '<div class="record-panel record-empty">'.h($issue).'</div>';
        return;
    }
    $storage=rec_storage_page($page,$scope);
    $def=rec_scoped_def($storage,$scope);
    if (!$def) throw new DomainException(tx('页面不存在。','Page not found.'));
    [$where,$params,$query]=rec_filters($storage);
    $edit=rec_unsigned($_GET['edit']??'');
    $remove=rec_unsigned($_GET['remove']??'');
    if ($remove) { rec_remove($page,$def,$query,$remove,$storage,$where,$params,$edit===$remove); return; }
    if ($edit || (($_GET['mode']??'')==='new' && !isset($query['legacy']))) {
        rec_form($page,$def,$query,$edit,$storage,$where,$params);
        return;
    }
    if (in_array($_GET['saved']??'',['add','edit','delete'],true)) echo '<p class="record-notice" role="status">'.h($_GET['saved']==='delete'?tx('记录已删除。','Record deleted.'):tx('记录已保存。','Record saved.')).'</p>';
    rec_tabs($storage,$query);
    if ($page==='channels') rec_legacy_links();
    if (isset($query['legacy'])) {
        $back=isset($query['channel'])
            ? rec_link('channel',tx('返回店铺列表','Back to stores'),['channel'=>$query['channel']])
            : rec_link('channels',tx('返回业务板块管理','Back to business area management'));
        echo '<div class="record-panel record-context">'.h(tx('旧版记录','Legacy records')).' · '.$back.'</div>';
    }
    [$select,$from]=rec_query($storage);
    $isTikTokDaily=$scope['account'] && in_array($storage,['sales','orders','ads'],true) &&
        rec_scalar("SELECT 1 FROM op_channels WHERE id=? AND code='tiktok'",[$scope['channel']]);
    if ($isTikTokDaily) require_once __DIR__.'/tiktok-daily.php';
    if ($isTikTokDaily && $storage==='ads') {
        echo '<div class="record-tools">',rec_link('ad-spend',tx('广告消耗周结','Weekly ad spend'),$scope,'record-button secondary'),'</div>';
    }
    rec_summary($storage,$where,$params,$from,isset($def['fields']['advance_cents']),$isTikTokDaily?$scope['account']:0);
    if ($isTikTokDaily) {
        if ($storage==='sales') {
            rec_tiktok_daily_sales_detail($scope);
        } elseif ($storage==='ads') {
            rec_tiktok_daily_detail($scope,'ad_topup_cents',tx('日报广告充值','Daily record ad top-ups'),tx('充值金额（USD）','Top-up amount (USD)'),true);
        } else {
            rec_tiktok_daily_detail($scope,'commission_orders',tx('日报刷单数量','Daily record commission orders'),tx('刷单数量','Commission order count'));
        }
    }
    $total=(int)rec_scalar("SELECT COUNT(*) FROM $from $where",$params);
    $last=max(1,(int)ceil($total/25));
    $current=min($last,max(1,rec_unsigned($_GET['pg']??'')));
    $offset=($current-1)*25;
    $rows=rec_all("SELECT $select FROM $from $where ORDER BY ".$def['sort']." LIMIT 25 OFFSET ".$offset,$params);
    echo '<section class="record-panel"><div class="record-tools">';
    rec_filter_controls($storage,$query);
    if (!isset($query['legacy'])) echo rec_link($page,'＋ '.tx('新增','Add ').$def['singular'],$query+['mode'=>'new'],'record-button');
    echo '</div>';
    if ($rows) rec_table($page,$def,$rows,$query);
    else echo '<div class="record-empty"><strong>'.h(tx('暂无记录','No records yet')).'</strong><p>'.h($query ? tx('可以新增记录，或调整筛选条件。','Add a record or change your filters.') : tx('添加第一条记录后，就能在这里查看和编辑。','Add your first record to view and edit it here.')).'</p></div>';
    echo '<div class="record-pager"><span>'.h(tx('共 '.$total.' 条记录',$total.' '.($total===1?'record':'records'))).'</span>';
    if ($last>1) {
        if ($current>1) echo rec_link($page,tx('上一页','Previous'),$query+['pg'=>$current-1]);
        echo '<span>'.h($current.' / '.$last).'</span>';
        if ($current<$last) echo rec_link($page,tx('下一页','Next'),$query+['pg'=>$current+1]);
    }
    echo '</div></section>';
}
