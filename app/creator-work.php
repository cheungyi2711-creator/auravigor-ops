<?php
declare(strict_types=1);

function creator_init(): void
{
    static $ready=false;
    if ($ready) return;
    records_init();
    $check="SELECT 1 FROM sqlite_master WHERE type='table' AND name='op_creator_collaborations'";
    $hasCurrency="SELECT 1 FROM pragma_table_info('op_creator_collaborations') WHERE name='fee_currency'";
    if (rec_scalar($hasCurrency)) {
        $ready=true;
        return;
    }
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        if (!rec_scalar($check)) {
            $db->exec(<<<'SQL'
ALTER TABLE op_creators ADD COLUMN whatsapp TEXT NOT NULL DEFAULT '';
CREATE TABLE op_creator_connections (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    day TEXT NOT NULL,
    connected INTEGER NOT NULL CHECK (connected>=0),
    ver INTEGER NOT NULL DEFAULT 1,
    PRIMARY KEY (account_id,day)
) WITHOUT ROWID;
CREATE TABLE op_creator_collaborations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    creator_id INTEGER NOT NULL REFERENCES op_creators(id),
    product_id INTEGER REFERENCES op_products(id),
    created_day TEXT NOT NULL,
    fee_cents INTEGER CHECK (fee_cents>0),
    fee_currency TEXT NOT NULL DEFAULT 'USD' CHECK (fee_currency IN ('USD','CNY')),
    shipped INTEGER NOT NULL DEFAULT 0 CHECK (shipped IN (0,1)),
    recovered_day TEXT,
    videos INTEGER NOT NULL DEFAULT 0 CHECK (videos>=0),
    request_key TEXT NOT NULL,
    ver INTEGER NOT NULL DEFAULT 1,
    UNIQUE (account_id,request_key),
    CHECK (product_id IS NOT NULL OR (shipped=0 AND recovered_day IS NULL)),
    CHECK ((recovered_day IS NULL AND videos=0) OR (recovered_day IS NOT NULL AND videos>0))
);
CREATE INDEX op_creator_work_directory ON op_creator_collaborations(creator_id);
CREATE INDEX op_creator_work_product ON op_creator_collaborations(product_id);
CREATE INDEX op_creator_work_listing ON op_creator_collaborations(account_id,id DESC);
CREATE INDEX op_creator_work_returns ON op_creator_collaborations(account_id,recovered_day) WHERE recovered_day IS NOT NULL;
SQL);
        }
        if (!rec_scalar($hasCurrency)) {
            $db->exec("ALTER TABLE op_creator_collaborations ADD COLUMN fee_currency
                TEXT NOT NULL DEFAULT 'USD' CHECK (fee_currency IN ('USD','CNY'))");
        }
        $db->exec('COMMIT');
        $ready=true;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function creator_recovered_videos(int $accountId,array $month): int
{
    creator_init();
    return (int)rec_scalar('SELECT COALESCE(SUM(videos),0) FROM op_creator_collaborations
        WHERE account_id=? AND recovered_day>=? AND recovered_day<?',[$accountId,...$month]);
}

function creator_context(string $page): array
{
    records_init();
    $scope=rec_scope($page);
    if (($_GET['legacy']??'')==='1' || (!$scope['account'] && !$scope['channel'])) return [[],[],null];
    $issue=rec_scope_issue($page,$scope);
    if ($issue!=='') return [$scope,[],$issue];
    creator_init();
    $account=rec_one('SELECT a.name,a.platform,c.code AS channel_code FROM op_accounts a
        JOIN op_channels c ON c.id=a.channel_id WHERE a.id=?',[$scope['account']]);
    return [$scope,$account,null];
}

function creator_field(string $key,string $type,string $label,bool $required=true,array $choices=[]): mixed
{
    return rec_parse_field(['label'=>$label,'type'=>$type,'required'=>$required,'choices'=>$choices],$_POST[$key]??'');
}

function creator_fee_currencies(): array
{
    return ['USD'=>tx('美元（USD）','US dollars (USD)'), 'CNY'=>tx('人民币（CNY）','Chinese yuan (CNY)')];
}

function creator_save_redirect(string $page,array $scope,bool $deleted=false): never
{
    header('Location: '.rec_url($page,$scope+['saved'=>$deleted?'delete':'1']),true,303);
    exit;
}

function creator_stale(): DomainException
{
    return new DomainException(tx('这条记录已被修改或删除，请重新打开后再试。','This record changed or was deleted. Reopen it and try again.'));
}

function creator_directory_post(): void
{
    [$scope,,$issue]=creator_context('creators');
    if (!$scope) {
        records_post('creators');
        return;
    }
    if ($issue!==null) throw new DomainException($issue);
    $action=$_POST['record_action']??'';
    if (!in_array($action,['add','edit','delete'],true)) throw creator_stale();
    $id=rec_unsigned($_POST['rid']??'');
    $version=rec_unsigned($_POST['ver']??'');
    $accountId=$scope['account'];
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $old=$action==='add' ? [] : rec_one('SELECT name,ver FROM op_creators WHERE id=? AND account_id=?',[$id,$accountId]);
        if ($action!=='add' && (!$old || (int)$old['ver']!==$version)) throw creator_stale();
        if ($action==='delete') {
            if (rec_scalar('SELECT 1 FROM op_creator_collaborations WHERE creator_id=? LIMIT 1',[$id])) {
                throw new DomainException(tx('这位达人还有合作跟进记录，请先处理关联记录。','This creator has collaboration records. Remove those records first.'));
            }
            $name=$old['name'];
            $db->prepare('DELETE FROM op_creators WHERE id=? AND account_id=?')->execute([$id,$accountId]);
        } else {
            $name=creator_field('name','text',tx('达人名称','Creator name'));
            $handle=creator_field('handle','text',tx('用户名','Username'),false);
            $whatsapp=creator_field('whatsapp','text',tx('WhatsApp 号码','WhatsApp number'),false);
            $tier=creator_field('tier','enum',tx('合作类型','Partnership tier'),true,creator_tiers());
            $notes=creator_field('notes','area',tx('备注','Notes'),false);
            if ($action==='add') {
                $id=1+max((int)rec_scalar('SELECT MAX(id) FROM op_creators'),
                    (int)rec_scalar("SELECT MAX(rid) FROM op_activity WHERE page='creators'"));
                $db->prepare("INSERT INTO op_creators(id,account_id,name,handle,whatsapp,tier,notes,paid)
                    VALUES (?,?,?,?,?,?,?,'unknown')")->execute([$id,$accountId,$name,$handle,$whatsapp,$tier,$notes]);
            } else {
                $db->prepare('UPDATE op_creators SET name=?,handle=?,whatsapp=?,tier=?,notes=?,ver=ver+1 WHERE id=? AND account_id=?')
                    ->execute([$name,$handle,$whatsapp,$tier,$notes,$id,$accountId]);
            }
        }
        $db->prepare("INSERT INTO op_activity(page,rid,day,title,detail,scope_channel,scope_account) VALUES('creators',?,?,?,?,?,?)
            ON CONFLICT(page,rid) DO UPDATE SET day=excluded.day,title=excluded.title,detail=excluded.detail,
            scope_channel=excluded.scope_channel,scope_account=excluded.scope_account")
            ->execute([$id,date('Y-m-d H:i:s'),$action,$name,$scope['channel'],$accountId]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    creator_save_redirect('creators',$scope,$action==='delete');
}

function creator_products(array $scope,array $account): array
{
    if (($account['platform']??'')!=='instagram') return rec_rel_options('product',$scope);
    $rows=rec_all("SELECT p.id,a.name || ' · ' || p.name label FROM op_products p
        JOIN op_accounts a ON a.id=p.account_id JOIN op_channels c ON c.id=a.channel_id
        WHERE c.code='tiktok' AND a.kind='shop' ORDER BY a.id,p.name");
    return array_column($rows,'label','id');
}

function creator_actual_day(string $field,string $label): string
{
    $day=creator_field($field,'date',$label);
    if ($day>date('Y-m-d')) throw new DomainException(tx('请选择今天或更早的日期。','Choose today or an earlier date.'));
    return $day;
}

function creator_save_day(int $accountId): void
{
    $day=creator_actual_day('day',tx('日期','Date'));
    $count=creator_field('connected','count',tx('当天新建联人数','New creator contacts'));
    $version=rec_unsigned($_POST['observed_ver']??'');
    $db=db();
    $nextVersion=random_int(2,PHP_INT_MAX);
    if ($version) {
        $original=creator_actual_day('observed_day',tx('原记录日期','Original record date'));
        if ($day!==$original && rec_scalar('SELECT 1 FROM op_creator_connections WHERE account_id=? AND day=?',[$accountId,$day])) {
            throw new DomainException(tx('该日期已有建联记录，请选择其他日期。','A contact record already exists for this date. Choose another date.'));
        }
        $change=$db->prepare('UPDATE op_creator_connections SET day=?,connected=?,ver=? WHERE account_id=? AND day=? AND ver=?');
        $change->execute([$day,$count,$nextVersion,$accountId,$original,$version]);
        if ($change->rowCount()!==1) throw creator_stale();
        return;
    }
    $change=$db->prepare('INSERT INTO op_creator_connections(account_id,day,connected,ver) VALUES(?,?,?,?) ON CONFLICT DO NOTHING');
    $change->execute([$accountId,$day,$count,$nextVersion]);
    if ($change->rowCount()!==1) {
        throw new DomainException(tx('该日期已有记录，请从列表打开该日期后再修改。','A record exists for this date. Open it from the list to update it.'));
    }
}

function creator_delete_day(int $accountId): void
{
    $day=creator_field('observed_day','date',tx('日期','Date'));
    $version=rec_unsigned($_POST['observed_ver']??'');
    $change=db()->prepare('DELETE FROM op_creator_connections WHERE account_id=? AND day=? AND ver=?');
    $change->execute([$accountId,$day,$version]);
    if ($change->rowCount()!==1) throw creator_stale();
}

function creator_save_followup(string $action,array $scope,array $account,bool $syncReimbursement): void
{
    $id=rec_unsigned($_POST['rid']??'');
    $version=rec_unsigned($_POST['ver']??'');
    $accountId=$scope['account'];
    if ($action!=='followup-add') {
        $old=rec_one('SELECT created_day,creator_id,fee_cents,fee_currency,ver FROM op_creator_collaborations WHERE id=? AND account_id=?',[$id,$accountId]);
        if (!$old || (int)$old['ver']!==$version) throw creator_stale();
    }
    if ($action==='followup-delete') {
        if ($syncReimbursement) reimbursement_remove_creator($id);
        db()->prepare('DELETE FROM op_creator_collaborations WHERE id=? AND account_id=?')->execute([$id,$accountId]);
        return;
    }
    $creatorId=rec_unsigned($_POST['creator_id']??'');
    if (!$creatorId || !rec_scalar('SELECT 1 FROM op_creators WHERE id=? AND account_id=?',[$creatorId,$accountId])) {
        throw new DomainException(tx('请选择当前账号达人私域库里的达人。','Choose a creator from this account’s directory.'));
    }
    $paid=creator_field('paid','enum',tx('是否付费','Payment'),true,creator_payment_choices());
    $createdDay=array_key_exists('created_day',$_POST)
        ? creator_actual_day('created_day',tx('合作登记日期','Collaboration date'))
        : ($old['created_day']??date('Y-m-d'));
    $fee=null;
    $currency='USD';
    if ($paid==='yes') {
        $fee=creator_field('fee_cents','amount',tx('付费金额','Payment amount'));
        $currency=array_key_exists('fee_currency',$_POST)
            ? creator_field('fee_currency','enum',tx('付费币种','Payment currency'),true,creator_fee_currencies())
            : ($old['fee_currency']??'USD');
    }
    $product=creator_field('product_id','product',tx('寄样产品','Sample product'),false);
    $shipped=0;
    $recoveredDay=null;
    $videos=0;
    if ($product!==null) {
        $owner=rec_one('SELECT p.account_id,a.kind,c.code FROM op_products p
            JOIN op_accounts a ON a.id=p.account_id JOIN op_channels c ON c.id=a.channel_id WHERE p.id=?',[$product]);
        $allowed=$account['platform']==='instagram'
            ? ($owner['code']??'')==='tiktok' && ($owner['kind']??'')==='shop'
            : (int)($owner['account_id']??0)===$accountId;
        if (!$allowed) {
            throw new DomainException(tx('请选择当前合作可用的寄样产品。','Choose a sample product available for this collaboration.'));
        }
        $shipped=creator_field('shipped','enum',tx('是否已寄样','Sample shipped'),true,creator_shipment_choices())==='yes' ? 1 : 0;
        if (creator_field('recovered','enum',tx('达人是否已发布视频','Has the creator published videos?'),true,creator_return_choices())==='yes') {
            $recoveredDay=creator_actual_day('recovered_day',tx('视频发布日期','Video publication date'));
            $videos=creator_field('videos','positive',tx('发布数量','Videos published'));
        }
    }
    if ($action==='followup-add') {
        $key=$_POST['request_key']??'';
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) throw creator_stale();
        $db=db();
        $insert=$db->prepare('INSERT INTO op_creator_collaborations(account_id,creator_id,product_id,created_day,fee_cents,
            fee_currency,shipped,recovered_day,videos,request_key) VALUES (?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(account_id,request_key) DO NOTHING');
        $insert->execute([$accountId,$creatorId,$product,$createdDay,$fee,$currency,$shipped,$recoveredDay,$videos,$key]);
        if ($syncReimbursement && $fee!==null && $insert->rowCount()===1) {
            reimbursement_sync_creator((int)$db->lastInsertId(),true);
        }
    } else {
        db()->prepare('UPDATE op_creator_collaborations SET creator_id=?,product_id=?,created_day=?,fee_cents=?,fee_currency=?,shipped=?,
            recovered_day=?,videos=?,ver=ver+1 WHERE id=? AND account_id=?')
            ->execute([$creatorId,$product,$createdDay,$fee,$currency,$shipped,$recoveredDay,$videos,$id,$accountId]);
        if ($syncReimbursement) reimbursement_sync_creator($id,$old['fee_cents']===null && $fee!==null,(int)$old['creator_id']);
    }
}

function creator_outreach_post(): void
{
    [$scope,$account,$issue]=creator_context('outreach');
    if (!$scope) {
        records_post('outreach');
        return;
    }
    if ($issue!==null) throw new DomainException($issue);
    $action=$_POST['record_action']??'';
    if (($_GET['mode']??'')==='history') {
        if (!in_array($action,['edit','delete'],true)) throw creator_stale();
        records_post('outreach');
        return;
    }
    if (!in_array($action,['daily-save','daily-delete','followup-add','followup-edit','followup-delete'],true)) throw creator_stale();
    $syncReimbursement=($account['channel_code']??null)==='tiktok' && str_starts_with($action,'followup-');
    if ($syncReimbursement) {
        require_once __DIR__.'/reimbursements.php';
        reimbursement_init();
    }
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        match ($action) {
            'daily-save'=>creator_save_day($scope['account']),
            'daily-delete'=>creator_delete_day($scope['account']),
            default=>creator_save_followup($action,$scope,$account,$syncReimbursement),
        };
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    creator_save_redirect('outreach',$scope,in_array($action,['daily-delete','followup-delete'],true));
}

require_once __DIR__.'/creator-views.php';
