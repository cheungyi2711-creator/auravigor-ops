<?php
declare(strict_types=1);

const REIMBURSEMENT_PAGE_SIZE = 25;

function reimbursement_init(): void
{
    static $ready=false;
    if ($ready) return;
    require_once __DIR__.'/creator-work.php';
    creator_init();
    $schema="SELECT name FROM pragma_table_info('op_reimbursements')";
    $additions=[
        'account_id'=>'INTEGER REFERENCES op_accounts(id)',
        'source_collaboration_id'=>'INTEGER REFERENCES op_creator_collaborations(id)',
        'source_editor_id'=>'INTEGER REFERENCES op_editors(id)',
        'registered_at'=>'TEXT',
        'reimbursed_at'=>'TEXT',
    ];
    if (array_diff(array_keys($additions),array_column(rec_all($schema),'name'))) {
        $db=db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_reimbursements (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_key TEXT NOT NULL UNIQUE,
    day TEXT NOT NULL,
    channel_id INTEGER REFERENCES op_channels(id),
    account_id INTEGER REFERENCES op_accounts(id),
    source_collaboration_id INTEGER REFERENCES op_creator_collaborations(id),
    source_editor_id INTEGER REFERENCES op_editors(id),
    category TEXT NOT NULL,
    title TEXT NOT NULL,
    amount_cents INTEGER NOT NULL CHECK(typeof(amount_cents)='integer' AND amount_cents>0),
    currency TEXT NOT NULL CHECK(currency IN ('CNY','USD')),
    reimbursed_day TEXT CHECK(reimbursed_day IS NULL OR reimbursed_day>=day),
    registered_at TEXT,
    reimbursed_at TEXT,
    ver INTEGER NOT NULL
);
SQL);
            $columns=array_flip(array_column(rec_all($schema),'name'));
            foreach (array_diff_key($additions,$columns) as $column=>$definition) {
                $db->exec("ALTER TABLE op_reimbursements ADD COLUMN $column $definition");
            }
            $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS op_reimbursements_creator_source
                ON op_reimbursements(source_collaboration_id) WHERE source_collaboration_id IS NOT NULL');
            $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS op_reimbursements_editor_source
                ON op_reimbursements(source_editor_id,day) WHERE source_editor_id IS NOT NULL');
            $db->exec('CREATE INDEX IF NOT EXISTS op_reimbursements_by_shop ON op_reimbursements(account_id,day)');
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    $ready=true;
}

function reimbursement_channels(): array
{
    records_init();
    $channels=[0=>tx('通用支出','General expense')];
    foreach (workspace_channels() as $row) $channels[(int)$row['id']]=workspace_channel_name($row);
    return $channels;
}

function reimbursement_shops(): array
{
    records_init();
    return array_column(rec_all("SELECT a.id,a.name FROM op_accounts a JOIN op_channels c ON c.id=a.channel_id
        WHERE c.code='tiktok' AND a.kind='shop' ORDER BY a.id"),'name','id');
}

function reimbursement_currencies(): array
{
    return ['CNY'=>tx('人民币（CNY）','Chinese yuan (CNY)'),'USD'=>tx('美元（USD）','US dollars (USD)')];
}

function reimbursement_scope(): array
{
    $filters=[];
    $status=$_GET['status']??'';
    if (in_array($status,['pending','reimbursed'],true)) $filters['status']=$status;
    $currency=$_GET['currency']??'';
    if (is_string($currency) && isset(reimbursement_currencies()[$currency])) $filters['currency']=$currency;
    $channel=$_GET['channel']??'';
    if (is_string($channel) && ctype_digit($channel) && isset(reimbursement_channels()[(int)$channel])) {
        $filters['channel']=(int)$channel;
    }
    $shop=rec_unsigned($_GET['account']??'');
    if ($shop && isset(reimbursement_shops()[$shop])) {
        $channelId=(int)rec_scalar('SELECT channel_id FROM op_accounts WHERE id=?',[$shop]);
        if (!isset($filters['channel']) || $filters['channel']===$channelId) {
            $filters['channel']=$channelId;
            $filters['account']=$shop;
        }
    }
    return $filters;
}

// Preserve pre-upgrade claims, but exclude unpaid collaborations from both
// the ledger and all status changes until the creator's payment is confirmed.
const REIMBURSEMENT_ELIGIBLE = '(source_collaboration_id IS NULL OR reimbursed_day IS NOT NULL
    OR EXISTS (SELECT 1 FROM op_creator_collaborations w
        WHERE w.id=op_reimbursements.source_collaboration_id AND w.payment_method IS NOT NULL))';

function reimbursement_where(array $filters,string $prefix=' WHERE '): array
{
    $conditions=[REIMBURSEMENT_ELIGIBLE];
    $params=[];
    if (isset($filters['channel'])) {
        if ((int)$filters['channel']===0) {
            $conditions[]='channel_id IS NULL';
        } else {
            $conditions[]='channel_id=?';
            $params[]=$filters['channel'];
        }
    }
    if (isset($filters['status'])) {
        $conditions[]=$filters['status']==='reimbursed' ? 'reimbursed_day IS NOT NULL' : 'reimbursed_day IS NULL';
    }
    if (isset($filters['currency'])) {
        $conditions[]='currency=?';
        $params[]=$filters['currency'];
    }
    if (isset($filters['account'])) {
        $conditions[]='account_id=?';
        $params[]=$filters['account'];
    }
    return [$conditions ? $prefix.implode(' AND ',$conditions) : '',$params];
}

function reimbursement_records_sql(): string
{
    return "SELECT id,day,channel_id,account_id,source_collaboration_id,source_editor_id,category,title,amount_cents,currency,
        reimbursed_day,registered_at,reimbursed_at,ver,
        CASE WHEN reimbursed_day IS NULL THEN 'pending' ELSE 'reimbursed' END status FROM op_reimbursements";
}

function reimbursement_is_linked(array $row): bool
{
    return isset($row['source_collaboration_id']) || isset($row['source_editor_id']);
}

function reimbursement_find(int $id): array
{
    reimbursement_init();
    return rec_one(reimbursement_records_sql().' WHERE id=? AND '.REIMBURSEMENT_ELIGIBLE,[$id]);
}

function reimbursement_list(array $filters,int $limit,int $offset): array
{
    reimbursement_init();
    [$where,$params]=reimbursement_where($filters);
    return rec_all(reimbursement_records_sql().$where.' ORDER BY day DESC,id DESC LIMIT ? OFFSET ?',
        [...$params,$limit,$offset]);
}

function reimbursement_count(array $filters): int
{
    reimbursement_init();
    [$where,$params]=reimbursement_where($filters);
    return (int)rec_scalar('SELECT COUNT(*) FROM op_reimbursements'.$where,$params);
}

function reimbursement_totals(array $filters=[]): array
{
    reimbursement_init();
    $blank=['amount_cents'=>0,'count'=>0];
    $currencies=isset($filters['currency']) ? [$filters['currency']] : array_keys(reimbursement_currencies());
    $totals=array_fill_keys($currencies,['pending'=>$blank,'reimbursed'=>$blank]);
    unset($filters['status']);
    [$where,$params]=reimbursement_where($filters);
    $rows=rec_all("SELECT currency,reimbursed_day IS NOT NULL AS paid,
        SUM(amount_cents) amount_cents,COUNT(*) count FROM op_reimbursements".$where.' GROUP BY currency,paid',$params);
    foreach ($rows as $row) {
        $totals[$row['currency']][$row['paid']?'reimbursed':'pending']=[
            'amount_cents'=>(int)$row['amount_cents'],'count'=>(int)$row['count'],
        ];
    }
    return $totals;
}

function reimbursement_creator_entry(int $collaborationId): array
{
    return rec_one(reimbursement_records_sql().' WHERE source_collaboration_id=?',[$collaborationId]);
}

function reimbursement_remove_creator(int $collaborationId): void
{
    $entry=reimbursement_creator_entry($collaborationId);
    if (!$entry) return;
    if ($entry['reimbursed_day']!==null) {
        throw new DomainException(tx('这笔达人费用已报销。更正或删除费用前，请在报销表转回待报销。','This creator fee was reimbursed. Move it to pending before correcting or deleting the fee.'));
    }
    db()->prepare('DELETE FROM op_reimbursements WHERE id=?')->execute([$entry['id']]);
}

function reimbursement_sync_creator(int $collaborationId,array $old): void
{
    $entry=reimbursement_creator_entry($collaborationId);
    $record=rec_one("SELECT w.account_id,w.creator_id,w.contact_handle,w.created_day,w.fee_cents,w.fee_currency,w.payment_method,a.channel_id,
        COALESCE(w.contact_handle || ' · 第' || w.deal_no || '次合作',NULLIF(c.handle,''),c.name) creator
        FROM op_creator_collaborations w LEFT JOIN op_creators c ON c.id=w.creator_id AND c.account_id=w.account_id
        JOIN op_accounts a ON a.id=w.account_id JOIN op_channels ch ON ch.id=a.channel_id
        WHERE w.id=? AND ch.code='tiktok' AND a.kind='shop'",[$collaborationId]);
    if (!$record) throw new LogicException('Missing TikTok creator collaboration for reimbursement');
    $methodChanged=($old['payment_method']??null)!==$record['payment_method'];
    if ($record['fee_cents']===null || ($record['payment_method']===null && $methodChanged)) {
        reimbursement_remove_creator($collaborationId);
        return;
    }
    if ($record['payment_method']===null && !isset($entry['reimbursed_day'])) return;
    $day=$record['created_day'];
    $amount=(int)$record['fee_cents'];
    $currency=$record['fee_currency'];
    $title=$record['creator'];
    if (!$entry) {
        db()->prepare("INSERT INTO op_reimbursements
            (request_key,day,channel_id,account_id,source_collaboration_id,category,title,amount_cents,currency,registered_at,ver)
            VALUES(?,?,?,?,?,'达人视频',?,?,?,?,?)")
            ->execute([bin2hex(random_bytes(16)),$day,$record['channel_id'],$record['account_id'],$collaborationId,
                $title,$amount,$currency,date('Y-m-d H:i:s'),random_int(1,PHP_INT_MAX)]);
        return;
    }
    $feeChanged=$entry['day']!==$day || (int)$entry['amount_cents']!==$amount || $entry['currency']!==$currency;
    $creatorChanged=$record['contact_handle']!==null ? $entry['title']!==$title
        : (isset($old['creator_id']) && (int)$old['creator_id']!==(int)$record['creator_id']);
    if ($entry['reimbursed_day']!==null && ($feeChanged || $creatorChanged)) {
        throw new DomainException(tx('这笔达人费用已报销。更正金额、币种、日期或达人前，请在报销表转回待报销。','This creator fee was reimbursed. Move it to pending before correcting the amount, currency, date, or creator.'));
    }
    if ($feeChanged || $entry['title']!==$title || $methodChanged) {
        db()->prepare('UPDATE op_reimbursements SET day=?,title=?,amount_cents=?,currency=?,ver=? WHERE id=?')
            ->execute([$day,$title,$amount,$currency,random_int(1,PHP_INT_MAX),$entry['id']]);
    }
}

function reimbursement_sync_editor(int $editorId,string $day,int $amount,bool $newPayment=false): void
{
    $entry=rec_one(reimbursement_records_sql().' WHERE source_editor_id=? AND day=?',[$editorId,$day]);
    if (!$entry && !$newPayment) return;
    if (isset($entry['reimbursed_day']) && (int)$entry['amount_cents']!==$amount) {
        throw new DomainException(tx('这笔剪辑费已报销。更正或删除付款前，请在报销表转回待报销。',
            'This editing fee was reimbursed. Move it to pending before correcting or deleting the payment.'));
    }
    if ($amount===0) {
        if ($entry) db()->prepare('DELETE FROM op_reimbursements WHERE id=?')->execute([$entry['id']]);
        return;
    }
    $title=(string)rec_scalar('SELECT name FROM op_editors WHERE id=?',[$editorId]);
    if (!$entry) {
        db()->prepare("INSERT INTO op_reimbursements
            (request_key,day,source_editor_id,category,title,amount_cents,currency,registered_at,ver)
            VALUES(?,?,?,'剪辑外包',?,?,'CNY',?,?)")
            ->execute([bin2hex(random_bytes(16)),$day,$editorId,$title,$amount,date('Y-m-d H:i:s'),random_int(1,PHP_INT_MAX)]);
    } elseif ((int)$entry['amount_cents']!==$amount || $entry['title']!==$title) {
        db()->prepare('UPDATE op_reimbursements SET title=?,amount_cents=?,ver=? WHERE id=?')
            ->execute([$title,$amount,random_int(1,PHP_INT_MAX),$entry['id']]);
    }
}

function reimbursement_input(string $key,string $label,string $type,bool $required=true,array $choices=[]): mixed
{
    return rec_parse_field(['label'=>$label,'type'=>$type,'required'=>$required,'choices'=>$choices],$_POST[$key]??'');
}

function reimbursement_date(string $key,string $label,bool $required=true): string
{
    $day=reimbursement_input($key,$label,'date',$required);
    if ($day>date('Y-m-d')) throw new DomainException(tx('请选择今天或更早的日期。','Choose today or an earlier date.'));
    return $day;
}

function reimbursement_fields(): array
{
    $day=reimbursement_date('day',tx('支出日期','Expense date'));
    $channelKey=$_POST['channel_id']??'';
    if (!is_string($channelKey) || !ctype_digit($channelKey) || !isset(reimbursement_channels()[(int)$channelKey])) {
        throw new DomainException(tx('请选择归属项目。','Choose a project for this expense.'));
    }
    $channel=(int)$channelKey ?: null;
    $category=reimbursement_input('category',tx('支出类型','Expense category'),'text');
    $title=reimbursement_input('title',tx('支出名称','Expense name'),'text');
    $amount=reimbursement_input('amount_cents',tx('金额','Amount'),'amount');
    $currency=reimbursement_input('currency',tx('币种','Currency'),'enum',true,reimbursement_currencies());
    return [$day,$channel,$category,$title,$amount,$currency];
}

function reimbursement_paid_day(array $record,string $expenseDay,bool $statusOnly,string $today): ?string
{
    $status=$statusOnly || array_key_exists('status',$_POST) ? reimbursement_input(
        'status',tx('报销状态','Reimbursement status'),'enum',true,['pending'=>true,'reimbursed'=>true]
    ) : $record['status'];
    if ($status==='pending') return null;
    $entered=$statusOnly ? '' : reimbursement_date('reimbursed_day',tx('报销日期','Reimbursement date'),false);
    $paidDay=$entered!=='' ? $entered : ($record['reimbursed_day']??$today);
    if ($paidDay<$expenseDay) throw new DomainException(tx('报销日期应为支出当天或之后。','The reimbursement date must be on or after the expense date.'));
    return $paidDay;
}

function reimbursement_paid_time(array $record,?string $paidDay,string $now): ?string
{
    if ($paidDay===null) return null;
    return $record['reimbursed_day']===null ? $now : $record['reimbursed_at'];
}

function reimbursement_batch_mark(array $filters,string $now): int
{
    $selected=$_POST['selected']??[];
    if (!is_array($selected) || !array_is_list($selected) || !$selected || count($selected)>REIMBURSEMENT_PAGE_SIZE) {
        throw new DomainException(tx('请选择当前页的待报销记录。','Select pending expenses on the current page.'));
    }
    $versions=[];
    foreach ($selected as $token) {
        if (!is_string($token) || !preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D',$token,$parts)
            || (string)(int)$parts[1]!==$parts[1] || isset($versions[(int)$parts[1]])) {
            throw new DomainException(tx('所选记录无效，请刷新后重新勾选。','The selection is invalid. Refresh and select the expenses again.'));
        }
        $versions[(int)$parts[1]]=$parts[2];
    }
    $today=substr($now,0,10);
    [$scope,$params]=reimbursement_where($filters,' AND ');
    $mark=db()->prepare('UPDATE op_reimbursements SET reimbursed_day=?,reimbursed_at=?,ver=?
        WHERE id=? AND ver=? AND reimbursed_day IS NULL AND day<=?'.$scope);
    foreach ($versions as $id=>$version) {
        $mark->execute([$today,$now,random_int(1,PHP_INT_MAX),$id,$version,$today,...$params]);
        if ($mark->rowCount()!==1) {
            throw new DomainException(tx('有记录已变更或不在当前筛选范围内，请刷新后重新勾选。',
                'An expense changed or is outside the current filters. Refresh and select the expenses again.'));
        }
    }
    return count($versions);
}

function reimbursement_post(): void
{
    reimbursement_init();
    $action=$_POST['record_action']??'';
    if (!in_array($action,['add','edit','delete','status','batch-reimburse'],true)) {
        throw new DomainException(tx('操作无效。','Invalid action.'));
    }
    $filters=reimbursement_scope();
    $notice=['saved'=>$action];
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $now=date('Y-m-d H:i:s');
        $today=substr($now,0,10);
        if ($action==='batch-reimburse') {
            $notice=['saved'=>'batch','updated'=>reimbursement_batch_mark($filters,$now)];
        } elseif ($action==='add') {
            $key=$_POST['request_key']??'';
            if (!is_string($key) || !preg_match('/^[0-9a-f]{32}$/D',$key)) {
                throw new DomainException(tx('请重新打开新增表单。','Reopen the new expense form.'));
            }
            $db->prepare('INSERT INTO op_reimbursements(request_key,day,channel_id,category,title,amount_cents,currency,registered_at,ver)
                VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(request_key) DO NOTHING')
                ->execute([$key,...reimbursement_fields(),$now,random_int(1,PHP_INT_MAX)]);
        } else {
            $id=rec_unsigned($_POST['rid']??'');
            $version=$_POST['ver']??null;
            $record=$id ? reimbursement_find($id) : [];
            if (!$record || (string)$record['ver']!==$version) {
                throw new DomainException(tx('报销记录已修改或删除，请重新打开后再操作。','The expense changed or was deleted. Reopen it before continuing.'));
            }
            if (reimbursement_is_linked($record) && $action!=='status') {
                throw new DomainException(tx('请从关联的原始记录修改或删除这笔支出。','Edit or delete this expense from its linked source record.'));
            }
            if ($action==='delete') {
                $db->prepare('DELETE FROM op_reimbursements WHERE id=?')->execute([$id]);
            } elseif ($action==='status') {
                $paidDay=reimbursement_paid_day($record,$record['day'],true,$today);
                $db->prepare('UPDATE op_reimbursements SET reimbursed_day=?,reimbursed_at=?,ver=? WHERE id=?')
                    ->execute([$paidDay,reimbursement_paid_time($record,$paidDay,$now),random_int(1,PHP_INT_MAX),$id]);
            } else {
                $fields=reimbursement_fields();
                $paidDay=reimbursement_paid_day($record,$fields[0],false,$today);
                $db->prepare('UPDATE op_reimbursements SET day=?,channel_id=?,category=?,title=?,amount_cents=?,
                    currency=?,reimbursed_day=?,reimbursed_at=?,ver=? WHERE id=?')
                    ->execute([...$fields,$paidDay,reimbursement_paid_time($record,$paidDay,$now),random_int(1,PHP_INT_MAX),$id]);
            }
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    $page=rec_unsigned($_GET['pg']??'');
    if ($page>1) $filters['pg']=$page;
    header('Location: '.rec_url('reimbursements',$filters+$notice),true,303);
    exit;
}

require_once __DIR__.'/reimbursements-views.php';
