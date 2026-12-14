<?php
declare(strict_types=1);

function tiktok_daily_init(): void
{
    static $ready = false;
    if ($ready) return;
    records_init();
    $schema = "SELECT name FROM pragma_table_info('op_tiktok_daily_records')";
    $columnChecks = [
        'ad_topup_cents'=>"typeof(ad_topup_cents)='integer' AND ad_topup_cents>=0",
        'owned_videos_published'=>"typeof(owned_videos_published)='integer' AND owned_videos_published>=0",
        'sales_amount_cents'=>"typeof(sales_amount_cents)='integer' AND sales_amount_cents>=0",
        'has_refunds'=>'has_refunds IN (0,1)',
    ];
    $refundTable = "SELECT 1 FROM sqlite_master WHERE type='table' AND name='op_tiktok_daily_refunds'";
    if (array_diff(array_keys($columnChecks),array_column(rec_all($schema),'name')) || !rec_scalar($refundTable)) {
        $db = db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_tiktok_daily_records (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    day TEXT NOT NULL,
    sales_units INTEGER CHECK(sales_units >= 0),
    recovered_videos INTEGER CHECK(recovered_videos >= 0),
    connected_creators INTEGER CHECK(connected_creators >= 0),
    commission_orders INTEGER CHECK(commission_orders >= 0),
    commission_comments INTEGER CHECK(commission_comments >= 0),
    ad_topup_cents INTEGER CHECK(ad_topup_cents IS NULL OR (typeof(ad_topup_cents)='integer' AND ad_topup_cents>=0)),
    owned_videos_published INTEGER CHECK(owned_videos_published IS NULL OR (typeof(owned_videos_published)='integer' AND owned_videos_published>=0)),
    sales_amount_cents INTEGER CHECK(sales_amount_cents IS NULL OR (typeof(sales_amount_cents)='integer' AND sales_amount_cents>=0)),
    has_refunds INTEGER CHECK(has_refunds IN (0,1)),
    ver INTEGER NOT NULL,
    PRIMARY KEY (account_id,day)
) WITHOUT ROWID;
SQL);
            $existing = array_flip(array_column(rec_all($schema),'name'));
            foreach (array_diff_key($columnChecks,$existing) as $metric=>$check) {
                $db->exec("ALTER TABLE op_tiktok_daily_records ADD COLUMN $metric INTEGER CHECK($metric IS NULL OR ($check))");
            }
            $db->exec(<<<'SQL'
CREATE UNIQUE INDEX IF NOT EXISTS op_products_store_id ON op_products(id,account_id);
CREATE TABLE IF NOT EXISTS op_tiktok_daily_refunds (
    account_id INTEGER NOT NULL,
    day TEXT NOT NULL,
    product_id INTEGER NOT NULL,
    amount_cents INTEGER NOT NULL CHECK(typeof(amount_cents)='integer' AND amount_cents>0),
    PRIMARY KEY(account_id,day,product_id),
    FOREIGN KEY(account_id,day) REFERENCES op_tiktok_daily_records(account_id,day) ON DELETE CASCADE,
    FOREIGN KEY(product_id,account_id) REFERENCES op_products(id,account_id)
) WITHOUT ROWID;
CREATE INDEX IF NOT EXISTS op_tiktok_refunds_by_product ON op_tiktok_daily_refunds(product_id,account_id);
SQL);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    require_once __DIR__.'/tiktok-video-totals.php';
    tiktok_video_totals_init();
    $ready = true;
}

function tiktok_daily_context(): array
{
    records_init();
    $account = rec_one("SELECT a.id,a.name,a.channel_id FROM op_accounts a
        JOIN op_channels c ON c.id=a.channel_id WHERE a.id=? AND a.channel_id=? AND c.code='tiktok' AND a.kind='shop'",
        [rec_unsigned($_GET['account']??''),rec_unsigned($_GET['channel']??'')]);
    if (!$account) return [[],[],tx('请先进入一个 TikTok 店铺。','Open a TikTok store first.')];
    tiktok_daily_init();
    return [['channel'=>(int)$account['channel_id'],'account'=>(int)$account['id']],$account,null];
}

function tiktok_daily_metrics(): array
{
    return [
        'sales_units'=>tx('当天销量（件）','Units sold'),
        'sales_amount_cents'=>tx('当天店铺销售额（USD）','Store sales revenue (USD)'),
        'owned_videos_published'=>tx('当天自营发布视频（条）','In-house videos published'),
        'recovered_videos'=>tx('当天达人发布视频（条）','Creator videos published'),
        'connected_creators'=>tx('当天新建联达人（人）','New creator contacts'),
        'commission_orders'=>tx('当天刷单数（笔）','Commission orders'),
        'commission_comments'=>tx('当天刷评论数（条）','Commissioned comments'),
        'ad_topup_cents'=>tx('当天广告充值（USD）','Ad top-ups (USD)'),
    ];
}

function tiktok_daily_validate_day(mixed $input): string
{
    $day = rec_parse_field(['label'=>tx('日期','Date'),'type'=>'date','required'=>true],$input);
    if ($day>date('Y-m-d')) throw new DomainException(tx('请选择今天或更早的日期。','Choose today or an earlier date.'));
    return $day;
}

function tiktok_daily_selected_day(): string
{
    return tiktok_daily_validate_day($_GET['day']??date('Y-m-d'));
}

function tiktok_daily_find(int $accountId,string $day): array
{
    tiktok_daily_init();
    return rec_one('SELECT * FROM op_tiktok_daily_records WHERE account_id=? AND day=?',[$accountId,$day]);
}

function tiktok_daily_plans(int $accountId,string $day): array
{
    $selectedPeriod="CASE p.period WHEN 'week' THEN :week WHEN 'month' THEN :month END";
    return rec_all("SELECT p.id,p.title,p.status,p.ver,p.period,$selectedPeriod AS start_date,p.account_id IS NULL AS shared
        FROM op_plans p LEFT JOIN op_accounts owner ON owner.id=p.account_id
        WHERE COALESCE(p.channel_id,owner.channel_id)=(SELECT a.channel_id FROM op_accounts a
            JOIN op_channels c ON c.id=a.channel_id WHERE a.id=:account AND a.kind='shop' AND c.code='tiktok')
        AND (p.account_id=:account OR (p.account_id IS NULL AND EXISTS (
            SELECT 1 FROM op_tiktok_shared_plan_stores s WHERE s.plan_id=p.id AND s.account_id=:account
        ))) AND p.start_date<=($selectedPeriod)
        AND (p.start_date=($selectedPeriod) OR p.status='open' OR p.closed_on>=($selectedPeriod))
        ORDER BY CASE p.period WHEN 'week' THEN 0 ELSE 1 END,p.id",
        ['account'=>$accountId,'week'=>rec_plan_start('week',$day),'month'=>rec_plan_start('month',$day)]);
}

function tiktok_daily_history(int $accountId,int $limit=30,int $offset=0,bool $commentsOnly=false): array
{
    tiktok_daily_init();
    $condition = $commentsOnly ? ' AND commission_comments IS NOT NULL' : '';
    $rows=rec_all("SELECT d.*,CASE WHEN d.has_refunds IS NOT NULL THEN COALESCE((
        SELECT SUM(r.amount_cents) FROM op_tiktok_daily_refunds r WHERE r.account_id=d.account_id AND r.day=d.day
        ),0) END refund_total_cents FROM op_tiktok_daily_records d WHERE d.account_id=?$condition
        ORDER BY day DESC LIMIT ? OFFSET ?",[$accountId,$limit,$offset]);
    return $commentsOnly?$rows:tiktok_video_effective_daily_rows($rows,$accountId);
}

function tiktok_daily_refund_rows(int $accountId,string $day): array
{
    tiktok_daily_init();
    return rec_all('SELECT product_id,amount_cents FROM op_tiktok_daily_refunds
        WHERE account_id=? AND day=? ORDER BY product_id',[$accountId,$day]);
}

function tiktok_daily_metric_list(int $accountId,string $metric,int $limit=25): array
{
    tiktok_daily_init();
    tiktok_daily_check_metric($metric);
    $rows=rec_all("SELECT day,$metric AS value FROM op_tiktok_daily_records
        WHERE account_id=? AND $metric IS NOT NULL ORDER BY day DESC LIMIT ?",[$accountId,$limit]);
    return $metric==='recovered_videos'?tiktok_video_effective_daily_rows($rows,$accountId,'value'):$rows;
}

function tiktok_daily_check_metric(string $metric): void
{
    if (!isset(tiktok_daily_metrics()[$metric])) throw new LogicException('Invalid TikTok daily metric');
}

function tiktok_daily_base_sql(string $metric): ?string
{
    return match ($metric) {
        'sales_units'=>"SELECT s.day,s.units value FROM op_sales s JOIN op_products p ON p.id=s.product_id
            WHERE p.account_id=:account AND s.period='day'",
        'sales_amount_cents'=>"SELECT s.day,s.amount_cents value FROM op_sales s JOIN op_products p ON p.id=s.product_id
            WHERE p.account_id=:account AND s.period='day' AND s.amount_cents IS NOT NULL",
        'commission_orders'=>'SELECT day,units value FROM op_orders WHERE account_id=:account',
        'ad_topup_cents'=>'SELECT day,amount_cents value FROM op_ads WHERE account_id=:account',
        'connected_creators'=>'SELECT day,connected value FROM op_creator_connections WHERE account_id=:account
            UNION ALL SELECT o.day,o.partnered FROM op_outreach o WHERE o.account_id=:account AND NOT EXISTS (
              SELECT 1 FROM op_creator_connections c WHERE c.account_id=o.account_id AND c.day=o.day)',
        'recovered_videos'=>'SELECT day,videos value FROM op_outreach WHERE account_id=:account
            UNION ALL SELECT recovered_day,videos FROM op_creator_publications
            WHERE account_id=:account AND recovered_day IS NOT NULL
            UNION ALL SELECT published_day,units FROM op_tiktok_video_publications
            WHERE account_id=:account AND deleted=0',
        default=>null,
    };
}

function tiktok_daily_legacy_totals(int $accountId,string $day): array
{
    require_once __DIR__.'/creator-work.php';
    creator_init();
    $totals = [];
    foreach (array_keys(tiktok_daily_metrics()) as $metric) {
        $source = tiktok_daily_base_sql($metric);
        if ($source===null) continue;
        $value = rec_scalar("SELECT SUM(value) FROM ($source) WHERE day=:day",['account'=>$accountId,'day'=>$day]);
        if ($value!==null) $totals[$metric] = (int)$value;
    }
    return $totals;
}

function tiktok_daily_total(int $accountId,string $metric,array $bounds,bool $includePeriodSales=false): int
{
    tiktok_daily_init();
    tiktok_daily_check_metric($metric);
    if (in_array($metric,['connected_creators','recovered_videos'],true)) {
        require_once __DIR__.'/creator-work.php';
        creator_init();
    }
    if (in_array($metric,['recovered_videos','owned_videos_published'],true)) {
        return tiktok_video_period_total($accountId,$metric,$bounds)??0;
    }
    $params = ['account'=>$accountId,'first'=>$bounds[0],'until'=>$bounds[1]];
    $filter = 'account_id=:account AND day>=:first AND day<:until';
    $saved = "SELECT day,$metric AS value FROM op_tiktok_daily_records WHERE $filter AND $metric IS NOT NULL";
    $base = tiktok_daily_base_sql($metric);
    if ($base===null) return (int)rec_scalar("SELECT SUM(value) FROM ($saved)",$params);

    $total = (int)rec_scalar("WITH saved AS ($saved), base AS ($base)
        SELECT (SELECT COALESCE(SUM(value),0) FROM saved) + (
            SELECT COALESCE(SUM(value),0) FROM base WHERE day>=:first AND day<:until
            AND NOT EXISTS (SELECT 1 FROM saved WHERE saved.day=base.day)
        )",$params);
    if ($metric==='sales_units' && $includePeriodSales) {
        $total += (int)rec_scalar("WITH period_rows AS (
            SELECT s.units,s.day,CASE s.period WHEN 'week' THEN date(s.day,'+7 days')
                ELSE date(s.day,'start of month','+1 month') END end_day
            FROM op_sales s JOIN op_products p ON p.id=s.product_id
            WHERE p.account_id=:account AND s.period IN ('week','month') AND s.day>=:first AND s.day<:until
        )
        SELECT SUM(r.units) FROM period_rows r WHERE r.end_day<=:until
            AND NOT EXISTS (SELECT 1 FROM op_tiktok_daily_records d WHERE d.account_id=:account
                AND d.sales_units IS NOT NULL AND d.day>=r.day AND d.day<r.end_day)",$params);
    }
    return $total;
}

function tiktok_daily_stale(): DomainException
{
    return new DomainException(tx('记录或计划已变更，请重新打开当天记录后再保存。','The record or a plan has changed. Reopen this date before saving.'));
}

function tiktok_daily_refunds_input(int $accountId): array
{
    $products=$_POST['refund_product_id']??null;
    $amounts=$_POST['refund_amount_cents']??null;
    if (!is_array($products) || !is_array($amounts) || !array_is_list($products) || !array_is_list($amounts)
        || !$products || count($products)!==count($amounts) || count($products)>50) {
        throw new DomainException(tx('请填写退款商品和金额，每天最多登记 50 种商品。','Enter a product and amount for each refund, up to 50 products.'));
    }
    $rows=[];
    foreach ($products as $index=>$product) {
        $id=rec_unsigned($product);
        if (!$id || !rec_scalar('SELECT 1 FROM op_products WHERE id=? AND account_id=?',[$id,$accountId])) {
            throw new DomainException(tx('请选择当前店铺的退款商品。','Select a refund product from this store.'));
        }
        if (isset($rows[$id])) {
            throw new DomainException(tx('同一款商品的退款请合并到一行。','Combine refunds for the same product on one row.'));
        }
        $rows[$id]=rec_parse_field([
            'label'=>tx('退款金额（USD）','Refund amount (USD)'),'type'=>'amount','required'=>true,
        ],$amounts[$index]);
    }
    return $rows;
}

function tiktok_daily_complete_plans(PDO $db,array $scope,string $day,array $selected): void
{
    if (!$selected) return;
    $plans = array_column(tiktok_daily_plans($scope['account'],$day),null,'id');
    $update = $db->prepare("UPDATE op_plans SET status='done',closed_on=?,ver=ver+1 WHERE id=?");
    foreach ($selected as $token) {
        if (!is_string($token) || !preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D',$token,$matches)) throw tiktok_daily_stale();
        $plan = $plans[$matches[1]]??null;
        if (!$plan || $plan['status']!=='open' || (string)$plan['ver']!==$matches[2]) throw tiktok_daily_stale();
        $update->execute([$day,$plan['id']]);
        unset($plans[$plan['id']]);
    }
}

function tiktok_daily_post(): void
{
    [$scope,,$issue] = tiktok_daily_context();
    if ($issue!==null) throw new DomainException($issue);
    $day = tiktok_daily_validate_day($_POST['day']??'');
    if ($day!==tiktok_daily_validate_day($_GET['day']??date('Y-m-d'))) throw tiktok_daily_stale();
    $action = $_POST['record_action']??'';
    $version = $_POST['ver']??null;
    if (!is_string($version) || !ctype_digit($version) || !in_array($action,['save','delete'],true)) throw tiktok_daily_stale();

    $values = [];
    $selected = [];
    $refunds = [];
    $accountId = $scope['account'];
    if ($action==='save') {
        require_once __DIR__.'/reimbursements.php';
        reimbursement_init();
        foreach (tiktok_daily_metrics() as $key=>$label) {
            $type = in_array($key,['ad_topup_cents','sales_amount_cents'],true) ? 'money' : 'count';
            $values[$key] = rec_parse_field(['label'=>$label,'type'=>$type,'required'=>true],$_POST[$key]??'');
        }
        $values['has_refunds']=(int)rec_parse_field([
            'label'=>tx('当天是否有退款','Whether there were refunds'),'type'=>'enum','required'=>true,
            'choices'=>[0=>true,1=>true],
        ],$_POST['has_refunds']??'');
        $selected = $_POST['complete_plan']??[];
        if (!is_array($selected) || !array_is_list($selected)) throw tiktok_daily_stale();
    }

    $db = db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        [,,$issue] = tiktok_daily_context();
        if ($issue!==null) throw new DomainException($issue);
        $current = tiktok_daily_find($accountId,$day);
        if ((string)($current['ver']??0)!==$version || ($action==='delete' && !$current)) throw tiktok_daily_stale();
        if ($action==='delete') {
            $db->prepare('DELETE FROM op_tiktok_daily_records WHERE account_id=? AND day=?')->execute([$accountId,$day]);
        } else {
            if ($values['has_refunds']) $refunds=tiktok_daily_refunds_input($accountId);
            creator_save_contacts($scope,$day,$values['connected_creators'],true);
            $columns = implode(',',array_keys($values));
            $placeholders = implode(',',array_fill(0,count($values)+3,'?'));
            $assignments = implode(',',array_map(static fn(string $key)=>"$key=excluded.$key",array_keys($values)));
            $db->prepare("INSERT INTO op_tiktok_daily_records(account_id,day,$columns,ver) VALUES($placeholders)
                ON CONFLICT(account_id,day) DO UPDATE SET $assignments,ver=excluded.ver")
                ->execute([$accountId,$day,...array_values($values),random_int(1,PHP_INT_MAX)]);
            $db->prepare('DELETE FROM op_tiktok_daily_refunds WHERE account_id=? AND day=?')->execute([$accountId,$day]);
            if ($refunds) {
                $addRefund=$db->prepare('INSERT INTO op_tiktok_daily_refunds(account_id,day,product_id,amount_cents) VALUES(?,?,?,?)');
                foreach ($refunds as $productId=>$amount) $addRefund->execute([$accountId,$day,$productId,$amount]);
            }
            tiktok_daily_complete_plans($db,$scope,$day,$selected);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    header('Location: '.rec_url('tiktok-daily',$scope+['day'=>$day,'saved'=>$action==='delete'?'delete':'1']),true,303);
    exit;
}

require_once __DIR__.'/tiktok-daily-views.php';
