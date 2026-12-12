<?php
declare(strict_types=1);
require_once __DIR__.'/business-db.php';

function rec_channel_name(string $name, ?string $code=null): string
{
    $defaults = ['amazon'=>['亚马逊','Amazon'], 'website'=>['独立站','Brand website'], 'social'=>['社媒','Social media']];
    if (isset($defaults[$code]) && $defaults[$code][0] === $name) return tx(...$defaults[$code]);
    return $name;
}

function rec_warehouse_name(string $name): string
{
    return match ($name) {
        '海外仓 1','海外仓1'=>tx('海外仓1','Warehouse 1'), '海外仓 2','海外仓2'=>tx('海外仓2','Warehouse 2'), default=>$name,
    };
}

function rec_defs(): array
{
    static $defs;
    if ($defs !== null) return $defs;
    $field = static fn($label,$en,$type='text',$required=true,$choices=[]) => ['label'=>tx($label,$en),'type'=>$type,'required'=>$required,'choices'=>$choices];
    $name = $field('名称','Name');
    $notes = $field('备注','Notes','area',false);
    $date = $field('日期','Date','date');
    $frequency=$field('统计粒度','Frequency','enum',true,['day'=>tx('按日','Daily'),'month'=>tx('按月','Monthly')]);
    $channel = $field('业务板块','Business area','channel');
    $optChannel = $field('业务板块','Business area','channel',false);
    $optAccount = $field('店铺 / 账号','Store / account','account',false);
    $creatorAccount = $field('达人所属账号','Creator account','creator_account',false);
    $tiers = ['standard'=>tx('普通达人','Standard'),'partner'=>tx('深度合作达人','Close partner')];
    $paid = $field('视频付费情况','Video payment','enum',true,[
        'unknown'=>tx('待确认','To confirm'),'no'=>tx('无需付费','Unpaid'),'yes'=>tx('需要付费','Paid'),
    ]);
    $defs = [];
    $add = static function($id,$title,$en,$singular,$enSingular,$fields,$cols,$sort='r.id DESC') use (&$defs) {
        $defs[$id] = ['title'=>tx($title,$en),'singular'=>tx($singular,$enSingular),'fields'=>$fields,'cols'=>$cols,'sort'=>$sort];
    };
    $add('channels','业务板块','Business areas','业务板块','business area',[
        'name'=>$name,'notes'=>$notes,
    ],['name','account_count','notes'],'r.id');
    $add('accounts','店铺与社媒账号','Stores and social accounts','店铺 / 账号','store / account',[
        'channel_id'=>$channel,'name'=>$field('店铺 / 账号名称','Store / account name'),
        'kind'=>$field('账号类别','Account type','enum',true,['shop'=>tx('店铺','Store'),'profile'=>tx('社媒账号','Social account'),'other'=>tx('其他','Other')]),
        'subtype'=>$field('店铺类型','Store model','text',false),'notes'=>$notes,
    ],['name','channel_id','kind','subtype','notes'],'r.id');
    $add('orders','刷单记录','Commission orders','刷单记录','commission order',[
        'day'=>$date,'channel_id'=>$optChannel,'account_id'=>$optAccount,'units'=>$field('订单数','Orders','positive'),
        'unit_cents'=>$field('每单佣金（RMB）','Commission per order (RMB)','money'),'notes'=>$notes,
    ],['day','channel_id','account_id','units','unit_cents','total_cents','notes'],'r.day DESC,r.id DESC');
    $add('warehouses','海外仓','Warehouses','海外仓','warehouse',[
        'name'=>$name,'notes'=>$notes,
    ],['name','sku_count','notes'],'r.id');
    $add('inventory','海外仓库存','Warehouse inventory','库存记录','inventory record',[
        'warehouse_id'=>$field('海外仓','Warehouse','warehouse'),'name'=>$field('货品 / SKU','Item / SKU'),
        'on_hand'=>$field('在库数量','On hand','count'),'in_transit'=>$field('在途数量','In transit','count'),
        'planned'=>$field('计划备货数量','Planned stock','count'),
        'cost_cents'=>$field('单件成本（USD）','Unit cost (USD)','money',false),
        'carrier'=>$field('头程物流公司','First-mile carrier','text',false),'notes'=>$notes,
    ],['warehouse_id','name','on_hand','in_transit','planned','cost_cents','carrier','notes'],'r.warehouse_id,r.name');
    $add('editors','剪辑外包','Freelance editors','剪辑人员','editor',[
        'name'=>$field('人员姓名','Editor name'),'wechat'=>$field('微信号','WeChat ID'),'notes'=>$notes,
    ],['name','wechat','notes']);
    $add('creators','达人私域库','Creator directory','达人','creator',[
        'account_id'=>$creatorAccount,'name'=>$field('达人名称','Creator name'),'handle'=>$field('账号 / 联系方式','Handle / contact','text',false),
        'tier'=>$field('合作类型','Partnership tier','enum',true,$tiers),'paid'=>$paid,'notes'=>$notes,
    ],['account_id','name','handle','tier','paid','notes']);
    $add('outreach','达人日报','Creator outreach','达人日报','outreach log',[
        'day'=>$date,'account_id'=>$creatorAccount,'contacted'=>$field('寻找达人数','Creators contacted','count'),
        'partnered'=>$field('新建合作数','New partnerships','count'),'videos'=>$field('达人发布视频数','Creator videos published','count'),
        'paid'=>$paid,'notes'=>$notes,
    ],['day','account_id','contacted','partnered','videos','paid','notes'],'r.day DESC,r.id DESC');
    $add('ads','广告充值','Ad top-ups','充值记录','top-up',[
        'day'=>$date,'channel_id'=>$optChannel,'account_id'=>$optAccount,'amount_cents'=>$field('充值金额（USD）','Top-up amount (USD)','amount'),'notes'=>$notes,
    ],['day','channel_id','account_id','amount_cents','notes'],'r.day DESC,r.id DESC');
    $add('products','店铺商品','Store products','店铺商品','product',[
        'account_id'=>$field('所属店铺','Store','shop'),'name'=>$field('商品名称','Product name'),
        'sku'=>$field('商品 SKU','SKU','text',false),'notes'=>$notes,
    ],['name','account_id','sku','notes']);
    $add('sales','商品销量','Product sales','销售记录','sales record',[
        'product_id'=>$field('店铺 / 商品','Store / product','product'),
        'period'=>$frequency,
        'day'=>$date,'units'=>$field('销售件数','Units sold','count'),'notes'=>$notes,
    ],['day','period','product_id','units','notes'],'r.day DESC,r.id DESC');
    $add('channel_sales','销售额','Sales revenue','销售额','revenue record',[
        'channel_id'=>$channel,'account_id'=>$field('店铺 / 账号','Store / account','shop',false),
        'period'=>$frequency,'day'=>$date,
        'amount_cents'=>$field('销售额（USD）','Sales revenue (USD)','money'),'notes'=>$notes,
    ],['day','period','amount_cents','notes'],'r.day DESC,r.id DESC');
    $add('plans','周计划与月计划','Weekly and monthly plans','计划','plan',[
        'period'=>$field('计划周期','Plan period','enum',true,['week'=>tx('周计划','Weekly'),'month'=>tx('月计划','Monthly')]),
        'start_date'=>$field('所属周期内的日期','Date within period','date'),
        'channel_id'=>$optChannel,'account_id'=>$optAccount,'title'=>$field('计划内容','Plan details','area')+['rows'=>8,'max_length'=>8000],
        'status'=>$field('完成状态','Status','enum',true,[
            'open'=>tx('进行中','In progress'),'done'=>tx('已完成','Completed'),'missed'=>tx('未完成','Unfinished'),
        ]),'reason'=>$field('未完成原因','Reason if unfinished','area',false),
        'completed_note'=>$field('完成备注','Completion notes','area',false),
    ],['start_date','period','status','reason','completed_note'],'r.start_date DESC,r.id DESC');
    return $defs;
}

function rec_query(string $page): array
{
    $select = 'r.*';
    $from = 'op_'.$page.' r';
    if ($page === 'channels') $select .= ',(SELECT COUNT(*) FROM op_accounts a WHERE a.channel_id=r.id) account_count';
    if ($page === 'warehouses') $select .= ',(SELECT COUNT(*) FROM op_inventory i WHERE i.warehouse_id=r.id) sku_count';
    if (in_array($page,['accounts','channel_sales'],true)) {
        $from .= ' LEFT JOIN op_channels c ON c.id=r.channel_id';
        $select .= ',c.name channel_name,c.code channel_code';
    }
    if ($page === 'sales') {
        $from .= ' JOIN op_products pr ON pr.id=r.product_id JOIN op_accounts a ON a.id=pr.account_id';
        $select .= ',pr.name product_name,a.name account_name';
    }
    if (in_array($page,['ads','outreach','orders','products','plans','creators','channel_sales'],true)) {
        $from .= ' LEFT JOIN op_accounts a ON a.id=r.account_id';
        $select .= ',a.name account_name';
    }
    if (in_array($page,['ads','orders','plans'],true)) {
        $from .= ' LEFT JOIN op_channels c ON c.id=COALESCE(r.channel_id,a.channel_id)';
        $select .= ',c.name channel_name,c.code channel_code,c.id channel_id';
    }
    if ($page==='plans') {
        $select.=',EXISTS (SELECT 1 FROM op_tiktok_shared_plan_stores s WHERE s.plan_id=r.id) is_tiktok_shared';
    }
    if ($page === 'inventory') {
        $from .= ' JOIN op_warehouses w ON w.id=r.warehouse_id';
        $select .= ',w.name warehouse_name';
    }
    if ($page === 'orders') $select .= ',r.units*r.unit_cents total_cents';
    return [$select,$from];
}

function rec_rel_options(string $type, array $scope = []): array
{
    $sql = match ($type) {
        'channel'=>'SELECT id,name,code FROM op_channels ORDER BY id',
        'warehouse'=>'SELECT id,name FROM op_warehouses ORDER BY id',
        'shop'=>"SELECT id,name FROM op_accounts WHERE kind='shop'",
        'account'=>'SELECT id,name FROM op_accounts ORDER BY id',
        'creator_account'=>"SELECT a.id,a.name FROM op_accounts a JOIN op_channels c ON c.id=a.channel_id WHERE (c.code='tiktok' AND a.kind='shop') OR (c.code='social' AND a.platform='instagram') ORDER BY a.id",
        'product'=>"SELECT p.id,a.name || ' · ' || p.name name FROM op_products p JOIN op_accounts a ON a.id=p.account_id",
    };
    $params = [];
    if ($type==='shop') {
        if (isset($scope['channel'])) {
            $sql.=' AND channel_id=?';
            $params[]=$scope['channel'];
        }
        $sql.=' ORDER BY id';
    } elseif ($type === 'product') {
        $conditions = [];
        foreach (['channel'=>'a.channel_id', 'account'=>'a.id'] as $filter=>$column) {
            if (!isset($scope[$filter])) continue;
            $conditions[] = $column.'=?';
            $params[] = $scope[$filter];
        }
        if ($conditions) $sql .= ' WHERE '.implode(' AND ',$conditions);
        $sql .= ' ORDER BY a.id,p.name';
    }
    $options=[];
    foreach (rec_all($sql,$params) as $r) {
        $options[(int)$r['id']] = match ($type) {
            'channel'=>rec_channel_name($r['name'],$r['code']), 'warehouse'=>rec_warehouse_name($r['name']), default=>$r['name'],
        };
    }
    return $options;
}

function rec_is_rel(string $type): bool
{
    return in_array($type,['channel','warehouse','account','shop','product','creator_account'],true);
}

function rec_unsigned(mixed $input): int
{
    if (!(is_string($input) || is_int($input)) || !ctype_digit((string)$input)) return 0;
    return max(0,(int)$input);
}

function rec_creator_account(int $id): bool
{
    return (bool)rec_scalar("SELECT 1 FROM op_accounts a JOIN op_channels c ON c.id=a.channel_id
        WHERE a.id=? AND ((c.code='tiktok' AND a.kind='shop') OR (c.code='social' AND a.platform='instagram'))",[$id]);
}

function rec_scope(string $page): array
{
    $account=in_array($page,['sales','orders','products','ads','outreach','creators','plans','channel_sales'],true) ? rec_unsigned($_GET['account']??'') : 0;
    $channel=in_array($page,['accounts','plans','sales','orders','products','ads','outreach','creators','channel_sales'],true) ? rec_unsigned($_GET['channel']??'') : 0;
    if (!$channel && $account) $channel=(int)rec_scalar('SELECT channel_id FROM op_accounts WHERE id=?',[$account]);
    return ['channel'=>$channel,'account'=>$account];
}

function rec_scoped_def(string $page,array $scope): ?array
{
    $def=rec_defs()[$page]??null;
    if ($page==='plans' && $scope['account'] &&
        rec_scalar("SELECT 1 FROM op_channels WHERE id=? AND code='tiktok'",[$scope['channel']])) {
        $def['fields']=array_slice($def['fields'],0,2,true)+[
            'plan_ownership'=>[
                'label'=>tx('计划归属','Plan ownership'),
                'type'=>'enum','required'=>true,
                'choices'=>[
                    'store'=>tx('仅当前店铺','This store only'),
                    'shared'=>tx('两个店铺共同','Shared by both stores'),
                ],
            ],
        ]+$def['fields'];
    }
    if ($page==='sales' && $scope['account'] &&
        rec_scalar("SELECT 1 FROM op_channels WHERE id=? AND code='tiktok'",[$scope['channel']])) {
        $frequency=$def['fields']['period']['choices'];
        $def['fields']['period']['choices']=['day'=>$frequency['day'],'week'=>tx('按周','Weekly'),'month'=>$frequency['month']];
        $notes=$def['fields']['notes'];
        unset($def['fields']['notes']);
        $def['fields']['amount_cents']=['label'=>tx('销售额（USD）','Sales revenue (USD)'),'type'=>'money','required'=>false];
        $def['fields']['notes']=$notes;
        $def['cols']=['day','period','product_id','units','amount_cents','notes'];
        return $def;
    }
    if ($page!=='orders' || !$scope['account'] ||
        !rec_scalar("SELECT 1 FROM op_channels WHERE id=? AND code IN ('tiktok','amazon')",[$scope['channel']])) return $def;

    $def['fields']['units']['label']=tx('刷单数量','Commission order count');
    $def['fields']['unit_cents']['label']=tx('每单刷单费用（RMB）','Fee per order (RMB)');
    $notes=$def['fields']['notes'];
    unset($def['fields']['notes']);
    $def['fields']['advance_cents']=['label'=>tx('垫资金额（USD）','Advance amount (USD)'),'type'=>'money','required'=>false];
    $def['fields']['recovered_cents']=['label'=>tx('已收回垫资款（RMB）','Advance recovered (RMB)'),'type'=>'money','required'=>false];
    $def['fields']['notes']=$notes;
    $def['cols']=['day','units','unit_cents','total_cents','advance_cents','recovered_cents','notes'];
    return $def;
}

function rec_account_required(string $page,?string $code): bool
{
    return match ($code) {
        'amazon'=>in_array($page,['sales','channel_sales','orders','ads','plans'],true),
        'website'=>in_array($page,['sales','channel_sales'],true),
        default=>false,
    };
}

function rec_channel_history_pages(int $channelId,string $code): array
{
    $history=[];
    foreach (['sales'=>'channel_sales','ads'=>'ads','orders'=>'orders','plans'=>'plans'] as $page=>$storage) {
        if (rec_account_required($page,$code) &&
            rec_scalar("SELECT 1 FROM op_$storage WHERE channel_id=? AND account_id IS NULL LIMIT 1",[$channelId])) {
            $history[]=$page;
        }
    }
    return $history;
}

function rec_scope_issue(string $page,array $scope,bool $allowChannelHistory=false): string
{
    ['channel'=>$channel,'account'=>$account]=$scope;
    if (!$channel && !$account) return '';
    $channelRow=$channel ? rec_one('SELECT code FROM op_channels WHERE id=?',[$channel]) : [];
    $accountRow=$account ? rec_one('SELECT channel_id,kind FROM op_accounts WHERE id=?',[$account]) : [];
    if (($channel && !$channelRow) || ($account && (!$accountRow || (int)$accountRow['channel_id']!==$channel))) {
        return tx('所选店铺或业务板块有误。','The selected store or business area is invalid.');
    }
    if (in_array($page,['outreach','creators'],true) && (!$account || !rec_creator_account($account))) {
        return tx('请选择 TikTok 店铺或 Instagram 账号。','Choose a TikTok store or the Instagram account.');
    }
    if ($channelRow['code']==='tiktok' && in_array($page,['sales','products','orders','ads','plans'],true) && ($accountRow['kind']??'')!=='shop') {
        return tx('请选择一个 TikTok 店铺。','Choose a TikTok store.');
    }
    if (rec_account_required($page,$channelRow['code']) && ($accountRow['kind']??'')!=='shop' &&
        !($allowChannelHistory && !$account)) {
        return $channelRow['code']==='website'
            ? tx('请先选择一个独立站。','Choose a website first.')
            : tx('请先选择一个亚马逊店铺。','Choose an Amazon store first.');
    }
    return '';
}

function rec_storage_page(string $page,array $scope): string
{
    if ($page==='sales' && $scope['channel']) {
        $code=(string)rec_scalar('SELECT code FROM op_channels WHERE id=?',[$scope['channel']]);
        if ($code!=='tiktok' && (!$scope['account'] || rec_account_required($page,$code))) return 'channel_sales';
    }
    return $page;
}

function rec_legacy_condition(string $page): string
{
    return match ($page) {
        'ads' => 'c.id IS NULL',
        'plans' => "(c.id IS NULL OR (c.code='tiktok' AND a.id IS NULL
            AND NOT EXISTS (SELECT 1 FROM op_tiktok_shared_plan_stores s WHERE s.plan_id=r.id)))",
        'creators','outreach' => "NOT EXISTS (SELECT 1 FROM op_accounts ac JOIN op_channels ch ON ch.id=ac.channel_id
            WHERE ac.id=r.account_id AND ((ch.code='tiktok' AND ac.kind='shop') OR (ch.code='social' AND ac.platform='instagram')))",
        'sales' => "a.channel_id NOT IN (SELECT id FROM op_channels WHERE code='tiktok')",
        default => '',
    };
}

function rec_filters(string $page): array
{
    $conditions = []; $params = []; $query = [];
    ['channel'=>$channel,'account'=>$aid]=rec_scope($page);
    $warehouse = rec_unsigned($_GET['warehouse'] ?? '');
    if ($channel) {
        $conditions[] = match($page) {
            'accounts','channel_sales'=>'r.channel_id=?',
            'ads','orders','plans'=>'c.id=?',default=>'a.channel_id=?',
        };
        $params[]=$channel; $query['channel']=$channel;
    }
    if ($warehouse && $page==='inventory') {
        $conditions[]='r.warehouse_id=?'; $params[]=$warehouse; $query['warehouse']=$warehouse;
    }
    if ($aid) {
        if ($page==='plans') {
            $conditions[]="(a.id=? OR (c.code='tiktok' AND r.account_id IS NULL AND EXISTS (
                SELECT 1 FROM op_tiktok_shared_plan_stores s WHERE s.plan_id=r.id AND s.account_id=?)))";
            $params[]=$aid;
        } else {
            $conditions[]='a.id=?';
        }
        $params[]=$aid; $query['account']=$aid;
    } elseif ($page==='channel_sales') {
        $conditions[]='r.account_id IS NULL';
    } elseif ($page==='plans') {
        $conditions[]='NOT EXISTS (SELECT 1 FROM op_tiktok_shared_plan_stores s WHERE s.plan_id=r.id)';
    }
    if ($channel && !$aid && ($_GET['legacy']??'')==='1' &&
        rec_account_required($page,(string)rec_scalar('SELECT code FROM op_channels WHERE id=?',[$channel]))) {
        if ($page!=='channel_sales') $conditions[]='r.account_id IS NULL';
        $query['legacy']='1';
    }
    if (!$channel && !$aid && ($_GET['legacy']??'')==='1' && ($legacy=rec_legacy_condition($page))!=='') {
        $conditions[]=$legacy;
        $query['legacy']='1';
    }
    if ($page==='plans' && in_array($_GET['period'] ?? '',['week','month'],true)) {
        $period=$_GET['period'];
        $conditions[]='r.period=?'; $params[]=$period; $query['period']=$period;
        if (($_GET['scope']??'')==='current') {
            $conditions[]='r.start_date=?'; $params[]=rec_plan_start($period); $query['scope']='current';
        }
    }
    return [$conditions ? ' WHERE '.implode(' AND ',$conditions) : '',$params,$query];
}

function rec_url(string $page, array $query=[]): string
{
    return '?'.http_build_query(['p'=>$page]+$query,'','&',PHP_QUERY_RFC3986);
}

function rec_link(string $page,string $label,array $query=[],string $class=''): string
{
    return '<a class="'.h($class).'" href="'.h(rec_url($page,$query)).'">'.h($label).'</a>';
}

function rec_cash(int $cents,string $symbol='$'): string
{
    return $symbol.number_format(intdiv($cents,100),0,'.',',').'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
}

function rec_parse_field(array $f, mixed $posted): mixed
{
    if (!is_string($posted)) throw new DomainException(tx('表单内容无效，请重新填写。','Invalid form value. Please check your entries.'));
    $v = trim($posted);
    $type=$f['type'];
    if ($v==='') {
        if ($f['required']) throw new DomainException(tx('请填写','Please enter ').$f['label'].tx('。','.'));
        return (rec_is_rel($type) || $type==='money') ? null : '';
    }
    $fail = static fn() => new DomainException($f['label'].tx('的值无效。',' is invalid.'));
    if ($type==='enum') {
        if (!isset($f['choices'][$v])) throw $fail();
        return $v;
    }
    if (rec_is_rel($type)) {
        $table=match($type) {'channel'=>'op_channels','warehouse'=>'op_warehouses','product'=>'op_products',default=>'op_accounts'};
        if (!ctype_digit($v) || !rec_scalar("SELECT 1 FROM ".$table." WHERE id=?".($type==='shop' ? " AND kind='shop'" : ''),[$v])) throw $fail();
        if ($type==='creator_account' && !rec_creator_account((int)$v)) throw $fail();
        return (int)$v;
    }
    if ($type==='date') {
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v);
        if (!$d || $d->format('Y-m-d')!==$v || $v<'1900-01-01' || $v>'2199-12-31') throw $fail();
        return $v;
    }
    if (in_array($type,['count','positive'],true)) {
        if (!preg_match('/^\d{1,7}$/D',$v) || ($type==='positive' && (int)$v===0)) throw $fail();
        return (int)$v;
    }
    if ($type==='money' || $type==='amount') {
        if (!preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/D',$v,$match)) throw $fail();
        $cents = (int)$match[1]*100+(int)str_pad($match[2]??'',2,'0');
        if ($cents===0 && $type==='amount') throw $fail();
        return $cents;
    }
    $max=$f['max_length']??($type==='area' ? 2000 : 160);
    if (!preg_match('//u',$v) || preg_match_all('/./us',$v)>$max) throw new DomainException($f['label'].tx('过长。',' is too long.'));
    return $v;
}

function rec_scope_record(string $storage,int $id,string $where,array $params): array
{
    [$select,$from]=rec_query($storage);
    $and=$where==='' ? ' WHERE ' : ' AND ';
    return rec_one("SELECT $select FROM $from $where $and r.id=?",[...$params,$id]);
}

function rec_assign_scope(string $page,array $row,array $scope,bool $isNew): array
{
    if ($page==='sales') {
        $product=rec_one('SELECT p.account_id,a.channel_id FROM op_products p JOIN op_accounts a ON a.id=p.account_id WHERE p.id=?',[$row['product_id']]);
        if (($scope['account'] && (int)$product['account_id']!==$scope['account']) ||
            ($scope['channel'] && (int)$product['channel_id']!==$scope['channel'])) {
            throw new DomainException(tx('请选择当前店铺的商品。','Select a product from the current store.'));
        }
        return $row;
    }
    if (!in_array($page,['channel_sales','ads','orders','plans','products','creators','outreach'],true)) return $row;

    if (array_key_exists('channel_id',$row) && $scope['channel']) $row['channel_id']=$scope['channel'];
    if (array_key_exists('account_id',$row) && $scope['account']) $row['account_id']=$scope['account'];
    $account=(int)($row['account_id']??0);
    $channel=(int)($row['channel_id']??0);
    $accountChannel=$account ? (int)rec_scalar('SELECT channel_id FROM op_accounts WHERE id=?',[$account]) : 0;
    if (($channel && $accountChannel && $channel!==$accountChannel) ||
        ($scope['channel'] && $accountChannel && $scope['channel']!==$accountChannel)) {
        throw new DomainException(tx('账号必须属于所选业务板块。','The account must belong to the selected business area.'));
    }
    if (array_key_exists('channel_id',$row) && $channel===0 && $accountChannel) $row['channel_id']=$accountChannel;
    $requiresAccount=$channel && rec_account_required($page,(string)rec_scalar('SELECT code FROM op_channels WHERE id=?',[$channel]));
    if ($page==='channel_sales' && $account && !$requiresAccount) {
        throw new DomainException(tx('此板块按板块记录销售额。','Record revenue at business-area level for this area.'));
    }
    if ($page==='orders' && !$channel && !$account) throw new DomainException(tx('请指定业务板块或店铺。','Choose a business area or store.'));
    if ($isNew && in_array($page,['creators','outreach','plans','ads'],true) && !$channel && !$account) {
        throw new DomainException(tx('请从所属业务板块或账号下录入。','Add this record from its business area or account.'));
    }
    if ($isNew && in_array($page,['creators','outreach'],true) && !$account) {
        throw new DomainException(tx('请选择 TikTok 店铺或 Instagram 账号。','Choose a TikTok store or the Instagram account.'));
    }
    if ($isNew || $account || $requiresAccount) {
        $issue=rec_scope_issue($page,['channel'=>$channel ?: $accountChannel,'account'=>$account]);
        if ($issue!=='') throw new DomainException($issue);
    }
    return $row;
}

function rec_tiktok_plan_members(array $scope): array
{
    $shops=rec_rel_options('shop',['channel'=>$scope['channel']]);
    if (count($shops)!==2 || !isset($shops[$scope['account']])) {
        throw new DomainException(tx('共同计划需要两个 TikTok 店铺，请检查店铺设置。','A shared plan needs two TikTok stores. Check the store settings.'));
    }
    return array_keys($shops);
}

function records_post(string $page): void
{
    records_init();
    $scope=rec_scope($page);
    $issue=rec_scope_issue($page,$scope,($_GET['legacy']??'')==='1');
    if ($issue!=='') throw new DomainException($issue);
    $storage=rec_storage_page($page,$scope);
    $def=rec_scoped_def($storage,$scope);
    $ownershipField=$def['fields']['plan_ownership']??null;
    $action=$_POST['record_action'] ?? null;
    if (!$def || !in_array($action,['add','edit','delete'],true)) throw new DomainException(tx('操作无效。','Invalid action.'));
    $id=$action==='add' ? 0 : rec_unsigned($_POST['rid']??'');
    $version=rec_unsigned($_POST['ver']??'');
    if ($action!=='add' && (!$id || !$version)) throw new DomainException(tx('记录无效，请刷新后重试。','Invalid record. Refresh and try again.'));
    $table='op_'.$storage;
    [$where,$params,$query]=rec_filters($storage);
    if ($action==='add' && isset($query['legacy'])) throw new DomainException(tx('请从所属业务板块录入新记录。','Add new records from the appropriate business area.'));
    if ($page==='accounts' && $action==='edit') {
        require_once __DIR__.'/tiktok-daily.php';
        tiktok_daily_init();
    }
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $source=$action!=='add' ? rec_scope_record($storage,$id,$where,$params) : [];
        if ($action!=='add' && (!$source || (int)$source['ver']!==$version)) {
            throw new DomainException(tx('这条记录已被修改或删除。请返回列表，重新打开记录。','This record changed or was removed. Reopen it from the list.'));
        }
        $wasShared=!empty($source['is_tiktok_shared']);
        if ($wasShared && !$ownershipField) {
            throw new DomainException(tx('请从参与的 TikTok 店铺打开这条共同计划。','Open this shared plan from a participating TikTok store.'));
        }
        if ($action==='delete') {
            $row=$source;
            $db->prepare("DELETE FROM $table WHERE id=?")->execute([$id]);
        } else {
            $row=[];
            foreach ($def['fields'] as $key=>$f) {
                if ($key==='plan_ownership') continue;
                if ($storage==='plans' && $action==='add' && in_array($key,['status','reason','completed_note'],true)) continue;
                $fixed=match ($key) {
                    'channel_id' => $scope['channel'] && in_array($storage,['channel_sales','ads','orders','plans'],true) ? (string)$scope['channel'] : null,
                    'account_id' => $scope['account'] && in_array($storage,['channel_sales','ads','orders','plans','products','creators','outreach'],true) ? (string)$scope['account'] : null,
                    default => null,
                };
                $previous=$key==='account_id' && $scope['channel'] && !$scope['account'] ? (string)($source[$key]??'') : '';
                $row[$key]=rec_parse_field($f,$fixed ?? $_POST[$key] ?? $previous);
            }
            $row=rec_assign_scope($storage,$row,$scope,$action==='add');
            $sharedMembers=[];
            $shared=false;
            if ($ownershipField) {
                $ownership=rec_parse_field($ownershipField,$_POST['plan_ownership']??($wasShared?'shared':'store'));
                $shared=$ownership==='shared';
                if ($shared) {
                    if (!$wasShared) $sharedMembers=rec_tiktok_plan_members($scope);
                    $row['account_id']=null;
                }
            }
            if (isset($def['fields']['advance_cents'])) {
                foreach (['advance_cents','recovered_cents'] as $key) {
                    $row[$key]=$row[$key]??(array_key_exists($key,$_POST) ? 0 : ($source[$key]??0));
                }
            }
            if ($action==='edit' && in_array($page,['warehouses','channels'],true)) {
                $label=$page==='channels' ? rec_channel_name($source['name'],$source['code']) : rec_warehouse_name($source['name']);
                if ($row['name']===$label) $row['name']=$source['name'];
            }
            if ($storage==='sales') {
                if (array_key_exists('amount_cents',$row) && !array_key_exists('amount_cents',$_POST)) {
                    $row['amount_cents']=$source['amount_cents']??null;
                }
                if ($row['period']!=='day') $row['day']=rec_plan_start($row['period'],$row['day']);
                $duration=match ($row['period']) {'week'=>'+7 days','month'=>'+1 month',default=>'+1 day'};
                $until=(new DateTimeImmutable($row['day']))->modify($duration)->format('Y-m-d');
                if (rec_scalar("SELECT 1 FROM op_sales WHERE product_id=? AND id<>? AND period<>?
                    AND CASE WHEN period='month' THEN date(day,'start of month') ELSE day END<?
                    AND CASE period WHEN 'week' THEN date(day,'+7 days') WHEN 'month' THEN date(day,'start of month','+1 month')
                        ELSE date(day,'+1 day') END>? LIMIT 1",
                    [$row['product_id'],$id,$row['period'],$until,$row['day']])) {
                    throw new DomainException(tx('该商品已有不同粒度且日期重叠的销量记录。请先调整已有记录。',
                        'This product has an overlapping sales record at another frequency. Adjust the existing record first.'));
                }
            } elseif ($storage==='channel_sales') {
                $month = substr($row['day'],0,7).'-01';
                if ($row['period']==='month') $row['day']=$month;
                if (rec_scalar("SELECT 1 FROM op_channel_sales WHERE channel_id=? AND account_id IS ? AND id<>? AND day>=?
                    AND day<date(?,'+1 month') AND period<>? LIMIT 1",
                    [$row['channel_id'],$row['account_id'],$id,$month,$month,$row['period']])) {
                    throw new DomainException(tx('本月已有其他粒度的销售额。请先调整重叠记录再更换统计粒度。',
                        'This month already has revenue at another frequency. Resolve the overlapping records before switching frequency.'));
                }
            }
            if ($page==='accounts' && $action==='edit' && $source['kind']==='shop' &&
                ($row['kind']!=='shop' || (int)$row['channel_id']!==(int)$source['channel_id'])) {
                $relatedTables=['products','orders','channel_sales','ads','plans','tiktok_daily_records','tiktok_shared_plan_stores','tiktok_weekly_ad_spend'];
                if (rec_scalar("SELECT 1 FROM pragma_table_info('op_reimbursements') WHERE name='account_id'")) {
                    $relatedTables[]='reimbursements';
                }
                foreach ($relatedTables as $related) {
                    if (rec_scalar("SELECT 1 FROM op_$related WHERE account_id=? LIMIT 1",[$id])) {
                        throw new DomainException(tx('此店铺已有业务记录，请保留所属板块和店铺类别。','This store has business records. Keep its business area and store account type.'));
                    }
                }
            }
            if ($page==='plans') {
                $row['start_date']=rec_plan_start($row['period'],$row['start_date']);
                if ($action==='add') $row['status']='open';
                if ($row['status']!=='missed') $row['reason']=$source['reason']??'';
                if ($row['status']!=='done') $row['completed_note']=$source['completed_note']??'';
            }
            $cols=array_keys($row);
            if ($action==='add') {
                // The activity row keeps the ID reserved after deletion so a stale form cannot target a new record.
                $id=1+max((int)rec_scalar("SELECT MAX(id) FROM $table"),(int)rec_scalar('SELECT MAX(rid) FROM op_activity WHERE page=?',[$storage]));
                $sql='INSERT INTO '.$table.' (id,'.implode(',',$cols).') VALUES ('.implode(',',array_fill(0,count($cols)+1,'?')).')';
                $db->prepare($sql)->execute([$id,...array_values($row)]);
            } else {
                $sql='UPDATE '.$table.' SET '.implode('=?,',$cols).'=?,ver=ver+1 WHERE id=?';
                $db->prepare($sql)->execute([...array_values($row),$id]);
            }
            if ($wasShared && !$shared) {
                $db->prepare('DELETE FROM op_tiktok_shared_plan_stores WHERE plan_id=?')->execute([$id]);
            }
            if ($sharedMembers) {
                $addMember=$db->prepare('INSERT INTO op_tiktok_shared_plan_stores(plan_id,account_id) VALUES(?,?)');
                foreach ($sharedMembers as $member) $addMember->execute([$id,$member]);
            }
        }
        $detail = $row['title'] ?? $row['name'] ?? $row['day'] ?? '';
        if ($storage==='plans' && preg_match('/^(.{120})./us',$detail,$preview)) $detail=$preview[1].'…';
        $activityAccount=$row['account_id']??($page==='sales' && isset($row['product_id'])
            ? rec_scalar('SELECT account_id FROM op_products WHERE id=?',[$row['product_id']]) : null);
        if ($ownershipField && $activityAccount===null) $activityAccount=$scope['account'];
        $activityChannel=$row['channel_id']??($activityAccount
            ? rec_scalar('SELECT channel_id FROM op_accounts WHERE id=?',[$activityAccount]) : null);
        $db->prepare('INSERT INTO op_activity (page,rid,day,title,detail,scope_channel,scope_account) VALUES (?,?,?,?,?,?,?)
            ON CONFLICT(page,rid) DO UPDATE SET day=excluded.day,title=excluded.title,detail=excluded.detail,
            scope_channel=excluded.scope_channel,scope_account=excluded.scope_account')
            ->execute([$storage,$id,date('Y-m-d H:i:s'),$action,$detail,$activityChannel,$activityAccount]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        if ($e instanceof PDOException && str_contains($e->getMessage(),'FOREIGN KEY')) throw new DomainException(tx('其他记录仍在使用这一项，请先调整关联记录。','Other records still reference this item. Update them first.'));
        if ($e instanceof PDOException && str_contains($e->getMessage(),'UNIQUE')) throw new DomainException(tx('已有相同的记录，请在列表中编辑原记录。','A matching record already exists. Edit it in the list.'));
        throw $e;
    }
    if ($page==='plans' && $action!=='delete') {
        if (isset($query['period']) && $query['period']!==$row['period']) unset($query['period'],$query['scope']);
        if (isset($query['scope']) && $row['start_date']!==rec_plan_start($row['period'])) unset($query['scope']);
    }
    if ($action==='edit' && isset($query['channel'],$query['legacy']) && !empty($row['account_id'])) {
        unset($query['legacy']);
        $query['account']=$row['account_id'];
    }
    if ($page==='outreach' && $scope['account'] && ($_GET['mode']??'')==='history') $query['mode']='history';
    header('Location: '.rec_url($page,$query+['saved'=>$action]),true,303);
    exit;
}

require_once __DIR__.'/business-views.php';
