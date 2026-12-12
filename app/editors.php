<?php
declare(strict_types=1);

function editors_init(): void
{
    records_init();
    if (rec_scalar("SELECT 1 FROM sqlite_master WHERE type='table' AND name='op_editor_days'")) return;
    db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_editor_days (
    editor_id INTEGER NOT NULL REFERENCES op_editors(id),
    day TEXT NOT NULL,
    assigned INTEGER NOT NULL DEFAULT 0 CHECK (assigned >= 0),
    completed INTEGER NOT NULL DEFAULT 0 CHECK (completed >= 0),
    paid_cents INTEGER NOT NULL DEFAULT 0 CHECK (paid_cents >= 0),
    work_version INTEGER NOT NULL DEFAULT 0,
    payment_version INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (editor_id,day)
) WITHOUT ROWID
SQL);
}

function editors_is_date(string $value): bool
{
    $day=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    return $day && $day->format('Y-m-d')===$value && $value>='1900-01-01' && $value<='2199-12-31';
}

function editors_period(): array
{
    $month=$_GET['month']??null;
    $today=date('Y-m-d');
    if (is_string($month)) {
        if (!preg_match('/^\d{4}-\d{2}$/D',$month) || !editors_is_date($month.'-01')) $month=substr($today,0,7);
        $start=$month.'-01';
        return ['start'=>$start,'end'=>(new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d'),'month'=>$month];
    }
    $day=$_GET['day']??$today;
    if (!is_string($day) || strlen($day)!==10 || !editors_is_date($day)) $day=$today;
    return ['start'=>$day,'end'=>(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d'),'day'=>$day];
}

function editors_query(array $period): array
{
    $query=isset($period['month']) ? ['month'=>$period['month']] : ['day'=>$period['day']];
    $page=rec_unsigned($_GET['pg']??'');
    if ($page>1) $query['pg']=$page;
    return $query;
}

function editors_field(string $key,string $label,string $type,bool $required=true): mixed
{
    return rec_parse_field(['label'=>$label,'type'=>$type,'required'=>$required],$_POST[$key]??'');
}

function editors_cash(int $cents): string
{
    return '¥'.number_format($cents/100,2,'.',',');
}

function editors_conflict(): DomainException
{
    return new DomainException(tx('这条记录已被更新，请返回列表后重新打开。','This record has changed. Return to the list and reopen it.'));
}

function editors_has_work(array $day): bool
{
    return (int)($day['assigned']??0)>0 || (int)($day['completed']??0)>0;
}

function editors_has_history(int $id): bool
{
    return (bool)rec_scalar('SELECT 1 FROM op_editor_days WHERE editor_id=?
        AND (assigned>0 OR completed>0 OR paid_cents>0) LIMIT 1',[$id]);
}

function editors_post(): void
{
    editors_init();
    $period=editors_period();
    $action=$_POST['record_action']??null;
    if (!in_array($action,['add','edit','delete','activity','payment','activity-delete','payment-delete'],true)) {
        throw new DomainException(tx('操作无效。','Invalid action.'));
    }
    if (in_array($action,['payment','payment-delete'],true)) {
        require_once __DIR__.'/reimbursements.php';
        reimbursement_init();
    }
    $id=rec_unsigned($_POST['rid']??'');
    $version=rec_unsigned($_POST['ver']??'');
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $editor=$action==='add' ? [] : rec_one('SELECT * FROM op_editors WHERE id=?',[$id]);
        if ($action!=='add' && !$editor) throw editors_conflict();
        if (in_array($action,['activity','payment','activity-delete','payment-delete'],true)) {
            $day=$period['day']??'';
            if ($day!==($_GET['day']??null) || $day>date('Y-m-d')) {
                throw new DomainException(tx('请选择今天或之前的日期。','Select today or an earlier date.'));
            }
            if (str_ends_with($action,'-delete')) {
                $mode=$action==='activity-delete'?'remove-activity':'remove-payment';
                if (rec_unsigned($_GET[$mode]??'')!==$id) throw editors_conflict();
                editors_delete_day($id,$day,$action,$version);
            } else {
                editors_save_day($id,$day,$action,$version);
            }
        } else {
            if ($action!=='add' && $version!==(int)$editor['ver']) throw editors_conflict();
            if ($action==='delete') {
                if (rec_unsigned($_GET['remove']??'')!==$id) throw editors_conflict();
                if (editors_has_history($id)) {
                    throw new DomainException(tx('请先处理这位剪辑人员关联的剪辑和付款记录。','Resolve this editor’s work and payment records first.'));
                }
                $db->prepare('DELETE FROM op_editor_days WHERE editor_id=?')->execute([$id]);
                $db->prepare('DELETE FROM op_editors WHERE id=?')->execute([$id]);
                $name=$editor['name'];
            } else {
                $name=editors_field('name',tx('人员姓名','Editor name'),'text');
                $notes=editors_field('notes',tx('备注','Notes'),'area',false);
                if ($action==='add') {
                    $id=1+max((int)rec_scalar('SELECT MAX(id) FROM op_editors'),(int)rec_scalar("SELECT MAX(rid) FROM op_activity WHERE page='editors'"));
                    $db->prepare("INSERT INTO op_editors(id,name,wechat,notes) VALUES(?,?,'',?)")->execute([$id,$name,$notes]);
                } else {
                    $db->prepare('UPDATE op_editors SET name=?,notes=?,ver=ver+1 WHERE id=?')->execute([$name,$notes,$id]);
                }
            }
            $db->prepare("INSERT INTO op_activity(page,rid,day,title,detail) VALUES('editors',?,?,?,?)
                ON CONFLICT(page,rid) DO UPDATE SET day=excluded.day,title=excluded.title,detail=excluded.detail")
                ->execute([$id,date('Y-m-d H:i:s'),$action,$name]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    header('Location: '.rec_url('editors',editors_query($period)+['saved'=>$action]),true,303);
    exit;
}

function editors_save_day(int $id,string $day,string $action,int $version): void
{
    $row=rec_one('SELECT * FROM op_editor_days WHERE editor_id=? AND day=?',[$id,$day]);
    if ($action==='payment') {
        $amount=editors_field('payment',tx('当日实付（人民币）','Daily payment (CNY)'),'money');
        $previousAmount=(int)($row['paid_cents']??0);
        if ($amount===$previousAmount) return;
        if ($version!==(int)($row['payment_version']??0)) throw editors_conflict();
        db()->prepare('INSERT INTO op_editor_days(editor_id,day,paid_cents,payment_version) VALUES(?,?,?,1)
            ON CONFLICT(editor_id,day) DO UPDATE SET paid_cents=excluded.paid_cents,payment_version=payment_version+1')
            ->execute([$id,$day,$amount]);
        reimbursement_sync_editor($id,$day,$amount,$previousAmount===0 && $amount>0);
        return;
    }
    $assigned=editors_field('assigned',tx('当日新增条数','Added that day'),'count');
    $completed=editors_field('completed',tx('当日已剪条数','Edited that day'),'count');
    if ($assigned===(int)($row['assigned']??0) && $completed===(int)($row['completed']??0)) return;
    if ($version!==(int)($row['work_version']??0)) throw editors_conflict();
    db()->prepare('INSERT INTO op_editor_days(editor_id,day,assigned,completed,work_version) VALUES(?,?,?,?,1)
        ON CONFLICT(editor_id,day) DO UPDATE SET assigned=excluded.assigned,completed=excluded.completed,work_version=work_version+1')
        ->execute([$id,$day,$assigned,$completed]);
}

function editors_delete_day(int $id,string $day,string $action,int $version): void
{
    $row=rec_one('SELECT * FROM op_editor_days WHERE editor_id=? AND day=?',[$id,$day]);
    if ($action==='payment-delete') {
        if (!$row || $version!==(int)$row['payment_version'] || (int)$row['paid_cents']===0) throw editors_conflict();
        db()->prepare('UPDATE op_editor_days SET paid_cents=0,payment_version=payment_version+1 WHERE editor_id=? AND day=?')
            ->execute([$id,$day]);
        reimbursement_sync_editor($id,$day,0);
        return;
    }
    if (!$row || $version!==(int)$row['work_version'] || !editors_has_work($row)) throw editors_conflict();
    // Retain the versions even when both amounts are zero so old forms cannot recreate the removed records.
    db()->prepare('UPDATE op_editor_days SET assigned=0,completed=0,work_version=work_version+1 WHERE editor_id=? AND day=?')
        ->execute([$id,$day]);
}

function editors_page(): void
{
    editors_init();
    $period=editors_period();
    $query=editors_query($period);
    foreach (['edit','remove','activity','payment','remove-activity','remove-payment'] as $mode) {
        $id=rec_unsigned($_GET[$mode]??'');
        if (!$id) continue;
        $editor=rec_one('SELECT * FROM op_editors WHERE id=?',[$id]);
        if (!$editor) {
            echo '<section class="record-panel"><p class="muted">'.h(tx('剪辑人员已不存在。','This editor no longer exists.')).'</p>'.
                rec_link('editors',tx('返回列表','Back to list'),$query,'record-button secondary').'</section>';
            return;
        }
        if ($mode==='edit' || $mode==='remove') editors_roster_form($mode,$query,$editor);
        else editors_day_form($mode,$query,$period,$editor);
        return;
    }
    if (($_GET['mode']??null)==='new') {
        editors_roster_form('add',$query);
        return;
    }
    $saved=$_GET['saved']??null;
    if (in_array($saved,['delete','activity-delete','payment-delete'],true)) {
        echo '<p class="record-notice" role="status">'.h(tx('记录已删除。','Record deleted.')).'</p>';
    } elseif (in_array($saved,['add','edit','activity','payment'],true)) {
        echo '<p class="record-notice" role="status">'.h(tx('记录已保存。','Record saved.')).'</p>';
    }
    editors_roster($period,$query);
}

function editors_rows(array $period,int $offset): array
{
    if (isset($period['day'])) {
        return rec_all(<<<'SQL'
SELECT r.id,r.name,r.notes,COALESCE(d.assigned,0) assigned,COALESCE(d.completed,0) completed,
       COALESCE(d.paid_cents,0) selected_paid,COALESCE(d.payment_version,0) payment_version
FROM op_editors r LEFT JOIN op_editor_days d ON d.editor_id=r.id AND d.day=:day
ORDER BY r.id LIMIT 25 OFFSET :offset
SQL, ['offset'=>$offset,'day'=>$period['day']]);
    }

    // Calculate backlog at the selected month-end. The running minimum accounts
    // for legacy completions with no earlier assignment in the ledger.
    return rec_all(<<<'SQL'
WITH roster AS (SELECT id,name,notes FROM op_editors ORDER BY id LIMIT 25 OFFSET :offset),
ledger AS (
    SELECT d.*, SUM(assigned-completed) OVER (
        PARTITION BY editor_id ORDER BY day ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW
    ) running_pending
    FROM op_editor_days d JOIN roster r ON d.editor_id=r.id
    WHERE d.day<:end
)
SELECT r.*, COALESCE(SUM(CASE WHEN d.day>=:start THEN d.completed END),0) completed,
       COALESCE(SUM(CASE WHEN d.day>=:start THEN d.paid_cents END),0) selected_paid,
       COALESCE((SELECT SUM(paid_cents) FROM op_editor_days all_days WHERE all_days.editor_id=r.id),0) lifetime_paid,
       COALESCE(SUM(d.assigned-d.completed),0)-MIN(0,COALESCE(MIN(d.running_pending),0)) pending
FROM roster r LEFT JOIN ledger d ON d.editor_id=r.id
GROUP BY r.id ORDER BY r.id
SQL, ['offset'=>$offset,'start'=>$period['start'],'end'=>$period['end']]);
}

function editors_roster(array $period,array $query): void
{
    $monthly=isset($period['month']);
    $today=date('Y-m-d');
    $paidLabel=$monthly?tx('本月已付（人民币）','Paid this month (CNY)'):tx('当日已付（人民币）','Paid that day (CNY)');
    $lifetimeLabel=tx('累计已付（人民币）','Total paid (CNY)');
    $statsHeadings=$monthly
        ? [tx('当月总条数','Total videos this month'),tx('已完成','Completed'),tx('待剪辑','Pending at month-end'),$paidLabel,$lifetimeLabel]
        : [tx('当日新增','Added that day'),tx('当日已剪','Edited that day'),$paidLabel];
    $totals=$monthly
        ? rec_one('SELECT COALESCE(SUM(paid_cents),0) lifetime,
            COALESCE(SUM(CASE WHEN day>=? AND day<? THEN paid_cents END),0) selected FROM op_editor_days',[$period['start'],$period['end']])
        : ['selected'=>rec_scalar('SELECT COALESCE(SUM(paid_cents),0) FROM op_editor_days WHERE day=?',[$period['day']])];
    $count=(int)rec_scalar('SELECT COUNT(*) FROM op_editors');
    $last=max(1,(int)ceil($count/25));
    $page=min($last,$query['pg']??1);
    $rows=editors_rows($period,($page-1)*25);
    $dayWritable=!$monthly && $period['day']<=$today;
    $selectedMonth=substr($period['start'],0,7);
    $currentMonth=substr($today,0,7);
    ?>
    <nav class="record-tabs" aria-label="<?=h(tx('查询时段','Reporting period'))?>">
        <?=rec_link('editors',tx('按日','Daily'),['day'=>$monthly && $selectedMonth===$currentMonth?$today:$period['start']],$monthly?'':'active')?>
        <?=rec_link('editors',tx('按月','Monthly'),['month'=>$selectedMonth],$monthly?'active':'')?>
    </nav>
    <div class="record-summary">
        <div><span><?=h($paidLabel)?></span><strong><?=h(editors_cash((int)$totals['selected']))?></strong></div>
        <?php if ($monthly): ?>
            <div><span><?=h($lifetimeLabel)?></span><strong><?=h(editors_cash((int)$totals['lifetime']))?></strong></div>
        <?php endif; ?>
    </div>
    <section class="record-panel">
        <div class="record-tools">
            <form class="record-filter editor-period-filter" method="get"><input type="hidden" name="p" value="editors">
                <label class="field"><?=h($monthly?tx('选择月份','Select month'):tx('选择日期','Select date'))?>
                <?php if ($monthly): ?>
                    <input type="month" name="month" value="<?=h($period['month'])?>" min="1900-01" max="2199-12" required>
                <?php else: ?>
                    <input type="date" name="day" value="<?=h($period['day'])?>" min="1900-01-01" max="2199-12-31" required>
                <?php endif; ?></label>
                <button type="submit" class="record-button secondary"><?=h(tx('查看','View'))?></button>
                <?=rec_link('editors',$monthly?tx('本月','This month'):tx('今天','Today'),
                    $monthly?['month'=>$currentMonth]:['day'=>$today],'record-button secondary')?>
            </form>
            <?=rec_link('editors',tx('＋ 新增剪辑人员','+ Add editor'),$query+['mode'=>'new'],'record-button')?>
        </div>
        <?php if (!$rows): ?>
            <div class="record-empty"><strong><?=h(tx('暂无剪辑人员','No editors yet'))?></strong></div>
        <?php else: ?>
            <div class="record-table-wrap"><table class="record-table"><thead><tr>
                <?php foreach ([tx('人员姓名','Editor name'),...$statsHeadings,tx('备注','Notes'),tx('操作','Actions')] as $heading): ?>
                    <th scope="col"><?=h($heading)?></th>
                <?php endforeach; ?>
            </tr></thead><tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <th scope="row"><?=h($row['name'])?></th>
                        <td><?=h($monthly?$row['completed']+$row['pending']:$row['assigned'])?></td>
                        <td><?=h($row['completed'])?></td>
                        <?php if ($monthly): ?><td><?=h($row['pending'])?></td><?php endif; ?>
                        <td>
                            <?php if ($dayWritable) editors_inline_payment($row,$query);
                            else echo h(editors_cash((int)$row['selected_paid'])); ?>
                        </td>
                        <?php if ($monthly): ?><td><?=h(editors_cash((int)$row['lifetime_paid']))?></td><?php endif; ?>
                        <td><?=nl2br(h($row['notes']?:'—'),false)?></td>
                        <td><div class="row-actions">
                            <?php if ($monthly): ?>
                                <?=rec_link('editors',tx('查看每日','View days'),$query+['details'=>$row['id']])?>
                            <?php elseif ($dayWritable): ?>
                                <?=rec_link('editors',editors_has_work($row)?tx('编辑剪辑','Edit work'):tx('记录剪辑','Log work'),$query+['activity'=>$row['id']])?>
                                <?php if (editors_has_work($row)) echo rec_link('editors',tx('删除剪辑','Delete work'),$query+['remove-activity'=>$row['id']],'record-danger'); ?>
                                <?php if ((int)$row['selected_paid']>0) echo rec_link('editors',tx('删除付款','Delete payment'),$query+['remove-payment'=>$row['id']],'record-danger'); ?>
                            <?php endif; ?>
                            <?=rec_link('editors',tx('编辑人员','Edit editor'),$query+['edit'=>$row['id']])?>
                            <?=rec_link('editors',tx('删除人员','Delete editor'),$query+['remove'=>$row['id']],'record-danger')?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        <div class="record-pager">
            <span><?=h(tx('共 '.$count.' 位剪辑人员',$count.' '.($count===1?'editor':'editors')))?></span>
            <?php if ($page>1) echo rec_link('editors',tx('上一页','Previous'),array_replace($query,['pg'=>$page-1])); ?>
            <?php if ($page<$last) echo rec_link('editors',tx('下一页','Next'),array_replace($query,['pg'=>$page+1])); ?>
        </div>
    </section>
    <?php
    $details=rec_unsigned($_GET['details']??'');
    if ($monthly && $details) editors_month_details($details,$period,$query);
}

function editors_inline_payment(array $row,array $query): void
{
    $submitted=($_POST['record_action']??null)==='payment' && rec_unsigned($_POST['rid']??'')===(int)$row['id'];
    $version=$submitted?rec_unsigned($_POST['ver']??''):(int)$row['payment_version'];
    $value=(int)$row['selected_paid']>0?number_format($row['selected_paid']/100,2,'.',''):'';
    ?>
    <form class="editor-payment row-actions" method="post" action="<?=h(rec_url('editors',$query))?>">
        <?=csrf_field()?><input type="hidden" name="record_action" value="payment">
        <input type="hidden" name="rid" value="<?=h($row['id'])?>">
        <input type="hidden" name="ver" value="<?=h($version)?>">
        <label class="field"><input aria-label="<?=h($row['name'].' · '.tx('当日实付金额（人民币）','Daily payment (CNY)'))?>"
            name="payment" type="number" min="0" max="9999999.99" step="0.01" inputmode="decimal" placeholder="0.00"
            required style="width:6.5rem" value="<?=h($submitted?editors_input('payment',$value):$value)?>"></label>
        <button class="record-button secondary" type="submit"><?=h(tx('保存','Save'))?></button>
    </form>
    <?php
}

function editors_month_details(int $id,array $period,array $query): void
{
    $editor=rec_one('SELECT name FROM op_editors WHERE id=?',[$id]);
    if (!$editor) return;
    $rows=rec_all('SELECT day,assigned,completed,paid_cents FROM op_editor_days WHERE editor_id=? AND day>=? AND day<?
        AND (assigned>0 OR completed>0 OR paid_cents>0) ORDER BY day DESC',[$id,$period['start'],$period['end']]);
    ?>
    <section class="record-panel" id="editor-days">
        <div class="panel-head"><h2><?=h($editor['name'].' · '.$period['month'])?></h2><?=rec_link('editors',tx('关闭明细','Close details'),$query,'record-button secondary')?></div>
        <?php if (!$rows): ?>
            <div class="record-empty"><strong><?=h(tx('当月暂无剪辑或付款记录','No work or payments this month'))?></strong></div>
        <?php else: ?>
            <div class="record-table-wrap"><table class="record-table"><thead><tr>
                <?php foreach ([tx('日期','Date'),tx('当日新增','Added that day'),tx('当日已剪','Edited that day'),tx('当日已付（人民币）','Daily payment (CNY)'),tx('操作','Actions')] as $heading): ?>
                    <th scope="col"><?=h($heading)?></th>
                <?php endforeach; ?>
            </tr></thead><tbody>
            <?php foreach ($rows as $row): ?>
                <tr><th scope="row"><?=h($row['day'])?></th><td><?=h($row['assigned'])?></td><td><?=h($row['completed'])?></td>
                    <td><?=h(editors_cash((int)$row['paid_cents']))?></td><td><div class="row-actions">
                    <?=rec_link('editors',editors_has_work($row)?tx('编辑剪辑','Edit work'):tx('记录剪辑','Log work'),['day'=>$row['day'],'activity'=>$id])?>
                    <?php if (editors_has_work($row)) echo rec_link('editors',tx('删除剪辑','Delete work'),['day'=>$row['day'],'remove-activity'=>$id],'record-danger'); ?>
                    <?=rec_link('editors',(int)$row['paid_cents']>0?tx('编辑付款','Edit payment'):tx('填写付款','Enter payment'),['day'=>$row['day'],'payment'=>$id])?>
                    <?php if ((int)$row['paid_cents']>0) echo rec_link('editors',tx('删除付款','Delete payment'),['day'=>$row['day'],'remove-payment'=>$id],'record-danger'); ?>
                </div></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
    <?php
}

function editors_roster_form(string $mode,array $query,array $editor=[]): void
{
    $action=match ($mode) {'remove'=>'delete','edit'=>'edit',default=>'add'};
    $title=match ($action) {
        'delete'=>tx('删除剪辑人员','Delete editor'),
        'edit'=>tx('编辑剪辑人员','Edit editor'),
        default=>tx('新增剪辑人员','Add editor'),
    };
    $hasHistory=$action==='delete' && editors_has_history((int)$editor['id']);
    ?>
    <section class="record-panel">
        <h2><?=h($title)?></h2>
        <form class="record-form" method="post" action="<?=h(rec_url('editors',$query+($action==='add'?['mode'=>'new']:[$mode=>$editor['id']])))?>">
            <?=csrf_field()?><input type="hidden" name="record_action" value="<?=h($action)?>">
            <?php if ($editor): ?>
                <input type="hidden" name="rid" value="<?=h($editor['id'])?>">
                <input type="hidden" name="ver" value="<?=h(rec_unsigned($_POST['ver']??$editor['ver']))?>">
            <?php endif; ?>
            <?php if ($action==='delete'): ?>
                <p class="record-hint"><?=h($editor['name'])?></p>
                <?php if ($hasHistory): ?>
                    <p class="record-hint"><?=h(tx('请先处理这位剪辑人员关联的剪辑和付款记录。','Resolve this editor’s work and payment records first.'))?></p>
                <?php endif; ?>
            <?php else: ?>
                <div class="field-grid">
                    <label class="field"><?=h(tx('人员姓名','Editor name'))?>
                        <input name="name" maxlength="160" required value="<?=h(editors_input('name',$editor['name']??''))?>"></label>
                    <label class="field field-wide"><?=h(tx('备注','Notes'))?>
                        <textarea name="notes" rows="3" maxlength="2000"><?=h(editors_input('notes',$editor['notes']??''))?></textarea></label>
                </div>
            <?php endif; ?>
            <div class="row-actions">
                <?php if (!$hasHistory): ?>
                    <button type="submit" class="record-button <?=$action==='delete'?'danger':''?>"><?=h($action==='delete'?tx('确认删除','Confirm deletion'):tx('保存','Save'))?></button>
                <?php endif; ?>
                <?=rec_link('editors',tx('返回列表','Back to list'),$query,'record-button secondary')?>
                <?php if ($action==='edit') echo rec_link('editors',tx('删除人员','Delete editor'),$query+['remove'=>$editor['id']],'record-danger'); ?>
            </div>
        </form>
    </section>
    <?php
}

function editors_input(string $key,string|int $fallback): string|int
{
    return is_string($_POST[$key]??null)?$_POST[$key]:$fallback;
}

function editors_day_form(string $mode,array $query,array $period,array $editor): void
{
    if (!isset($period['day']) || $period['day']>date('Y-m-d')) {
        echo '<section class="record-panel"><p class="muted">'.h(tx('请选择今天或之前的日期。','Select today or an earlier date.')).'</p>'.
            rec_link('editors',tx('返回列表','Back to list'),$query,'record-button secondary').'</section>';
        return;
    }
    $day=$period['day'];
    $row=rec_one('SELECT * FROM op_editor_days WHERE editor_id=? AND day=?',[$editor['id'],$day]);
    $payment=in_array($mode,['payment','remove-payment'],true);
    $remove=str_starts_with($mode,'remove-');
    $action=$remove?($payment?'payment-delete':'activity-delete'):$mode;
    $hasRecord=$payment?(int)($row['paid_cents']??0)>0:editors_has_work($row);
    if ($remove && !$hasRecord) {
        echo '<section class="record-panel"><p class="muted">'.h(tx('这条记录已不存在。','This record no longer exists.')).'</p>'.
            rec_link('editors',tx('返回列表','Back to list'),$query,'record-button secondary').'</section>';
        return;
    }
    $title=match ($mode) {
        'remove-payment'=>tx('删除付款记录','Delete payment'),
        'remove-activity'=>tx('删除剪辑记录','Delete work'),
        'payment'=>$hasRecord?tx('编辑付款','Edit payment'):tx('填写付款','Enter payment'),
        default=>$hasRecord?tx('编辑剪辑','Edit work'):tx('记录剪辑','Log work'),
    };
    $version=(int)($row[$payment?'payment_version':'work_version']??0);
    ?>
    <section class="record-panel">
        <h2><?=h($title)?></h2>
        <p class="muted"><?=h($editor['name'].' · '.$day)?></p>
        <form class="record-form" method="post" action="<?=h(rec_url('editors',$query+[$mode=>$editor['id']]))?>">
            <?=csrf_field()?><input type="hidden" name="record_action" value="<?=h($action)?>">
            <input type="hidden" name="rid" value="<?=h($editor['id'])?>">
            <input type="hidden" name="ver" value="<?=h(rec_unsigned($_POST['ver']??$version))?>">
            <?php if ($remove): ?>
                <p class="record-hint"><?=h($payment
                    ? tx('当日已付','Paid that day').' '.editors_cash((int)$row['paid_cents'])
                    : tx('当日新增','Added that day').' '.$row['assigned'].' · '.tx('当日已剪','Edited that day').' '.$row['completed'])?></p>
            <?php else: ?><div class="field-grid">
                <?php if ($payment): ?>
                    <label class="field"><?=h(tx('当日实付金额（人民币）','Daily payment (CNY)'))?>
                    <input name="payment" type="number" min="0" max="9999999.99" step="0.01" inputmode="decimal" required
                        value="<?=h(editors_input('payment',$hasRecord?number_format($row['paid_cents']/100,2,'.',''):''))?>"></label>
                <?php else: ?>
                    <label class="field"><?=h(tx('当日新增条数','Added that day'))?>
                    <input name="assigned" type="number" min="0" max="9999999" step="1" inputmode="numeric" required value="<?=h(editors_input('assigned',$row['assigned']??0))?>"></label>
                    <label class="field"><?=h(tx('当日已剪条数','Edited that day'))?>
                    <input name="completed" type="number" min="0" max="9999999" step="1" inputmode="numeric" required value="<?=h(editors_input('completed',$row['completed']??0))?>"></label>
                <?php endif; ?>
            </div><?php endif; ?>
            <div class="row-actions">
                <button type="submit" class="record-button <?=$remove?'danger':''?>"><?=h($remove?tx('确认删除','Confirm deletion'):tx('保存','Save'))?></button>
                <?=rec_link('editors',tx('返回列表','Back to list'),$query,'record-button secondary')?>
                <?php if (!$remove && $hasRecord) echo rec_link('editors',tx('删除记录','Delete record'),
                    $query+[$payment?'remove-payment':'remove-activity'=>$editor['id']],'record-danger'); ?>
            </div>
        </form>
    </section>
    <?php
}
