<?php
declare(strict_types=1);

function records_init(): void
{
    static $ready = false;
    if ($ready) return;
    $db = db();
    $db->exec('PRAGMA foreign_keys=ON');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() >= 12) {
        $ready = true;
        return;
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='op_activity'")->fetchColumn()) {
            $db->exec(<<<'SQL'
CREATE TABLE op_channels (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE COLLATE NOCASE, code TEXT UNIQUE,
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE op_accounts (
    id INTEGER PRIMARY KEY, channel_id INTEGER NOT NULL REFERENCES op_channels,
    name TEXT NOT NULL COLLATE NOCASE, kind TEXT NOT NULL, subtype TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1, UNIQUE(channel_id,name)
);
CREATE TABLE op_progress (
    id INTEGER PRIMARY KEY, day TEXT NOT NULL, channel_id INTEGER NOT NULL REFERENCES op_channels,
    title TEXT NOT NULL, notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX op_progress_by_channel ON op_progress(channel_id,day DESC);
CREATE INDEX op_progress_by_day ON op_progress(day DESC);
CREATE TABLE op_orders (
    id INTEGER PRIMARY KEY, day TEXT NOT NULL, account_id INTEGER NOT NULL REFERENCES op_accounts,
    units INTEGER NOT NULL, unit_cents INTEGER NOT NULL, notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX op_orders_by_account ON op_orders(account_id,day);
CREATE INDEX op_orders_by_day ON op_orders(day DESC);
CREATE TABLE op_warehouses (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE COLLATE NOCASE,
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE op_inventory (
    id INTEGER PRIMARY KEY, warehouse_id INTEGER NOT NULL REFERENCES op_warehouses,
    name TEXT NOT NULL COLLATE NOCASE, on_hand INTEGER NOT NULL, in_transit INTEGER NOT NULL,
    planned INTEGER NOT NULL, cost_cents INTEGER, carrier TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1, UNIQUE(warehouse_id,name)
);
CREATE TABLE op_editors (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL, wechat TEXT NOT NULL, notes TEXT NOT NULL DEFAULT '',
    ver INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE op_creators (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL, handle TEXT NOT NULL DEFAULT '', tier TEXT NOT NULL,
    paid TEXT NOT NULL, notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX op_creators_by_tier ON op_creators(tier);
CREATE TABLE op_outreach (
    id INTEGER PRIMARY KEY, day TEXT NOT NULL, account_id INTEGER REFERENCES op_accounts,
    contacted INTEGER NOT NULL, partnered INTEGER NOT NULL, videos INTEGER NOT NULL, paid TEXT NOT NULL,
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX op_outreach_by_day ON op_outreach(day DESC);
CREATE INDEX op_outreach_by_account ON op_outreach(account_id,day);
CREATE TABLE op_ads (
    id INTEGER PRIMARY KEY, day TEXT NOT NULL, account_id INTEGER REFERENCES op_accounts,
    amount_cents INTEGER NOT NULL, notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX op_ads_by_day ON op_ads(day DESC);
CREATE INDEX op_ads_by_account ON op_ads(account_id,day);
CREATE TABLE op_products (
    id INTEGER PRIMARY KEY, account_id INTEGER NOT NULL REFERENCES op_accounts,
    name TEXT NOT NULL COLLATE NOCASE, sku TEXT NOT NULL DEFAULT '', notes TEXT NOT NULL DEFAULT '',
    ver INTEGER NOT NULL DEFAULT 1, UNIQUE(account_id,name)
);
CREATE TABLE op_sales (
    id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES op_products,
    period TEXT NOT NULL, day TEXT NOT NULL, units INTEGER NOT NULL,
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1, UNIQUE(product_id,period,day)
);
CREATE INDEX op_sales_by_product ON op_sales(product_id,day);
CREATE INDEX op_sales_by_day ON op_sales(day DESC);
CREATE TABLE op_plans (
    id INTEGER PRIMARY KEY, period TEXT NOT NULL, start_date TEXT NOT NULL, title TEXT NOT NULL,
    channel_id INTEGER REFERENCES op_channels, status TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '',
    ver INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX op_plans_by_period ON op_plans(period,start_date,status);
CREATE INDEX op_plans_by_channel ON op_plans(channel_id,start_date);
CREATE TABLE op_activity (
    page TEXT NOT NULL, rid INTEGER NOT NULL, day TEXT NOT NULL, title TEXT NOT NULL,
    detail TEXT NOT NULL, PRIMARY KEY (page,rid)
);
CREATE INDEX op_activity_recent ON op_activity(day DESC);
INSERT INTO op_channels (id,name,code) VALUES
    (1,'TikTok','tiktok'),(2,'亚马逊','amazon'),(3,'独立站','website'),(4,'社媒','social');
INSERT INTO op_accounts (channel_id,name,kind,subtype) VALUES
    (1,'Auravigor Nutrition','shop','ACCU'),(1,'AuraVigor.US','shop','ACCU'),
    (4,'Instagram','profile',''),(4,'Facebook','profile','');
INSERT INTO op_warehouses (name) VALUES ('海外仓 1'),('海外仓 2');
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 2) {
            $db->exec(<<<'SQL'
ALTER TABLE op_accounts ADD COLUMN platform TEXT;
UPDATE op_accounts SET platform=CASE lower(name) WHEN 'instagram' THEN 'instagram' WHEN 'facebook' THEN 'facebook' END
    WHERE channel_id=(SELECT id FROM op_channels WHERE code='social') AND kind='profile'
    AND lower(name) IN ('instagram','facebook');
UPDATE op_accounts SET platform='instagram' WHERE id=3 AND platform IS NULL
    AND channel_id=(SELECT id FROM op_channels WHERE code='social') AND kind='profile'
    AND NOT EXISTS (SELECT 1 FROM op_accounts WHERE platform='instagram');
UPDATE op_accounts SET platform='facebook' WHERE id=4 AND platform IS NULL
    AND channel_id=(SELECT id FROM op_channels WHERE code='social') AND kind='profile'
    AND NOT EXISTS (SELECT 1 FROM op_accounts WHERE platform='facebook');
CREATE UNIQUE INDEX op_accounts_platform ON op_accounts(platform) WHERE platform IS NOT NULL;

ALTER TABLE op_creators ADD COLUMN account_id INTEGER REFERENCES op_accounts;
CREATE INDEX op_creators_by_account ON op_creators(account_id,tier);
ALTER TABLE op_ads ADD COLUMN channel_id INTEGER REFERENCES op_channels;
UPDATE op_ads SET channel_id=(SELECT channel_id FROM op_accounts WHERE id=op_ads.account_id);
CREATE INDEX op_ads_by_channel ON op_ads(channel_id,day);

CREATE TABLE op_orders_v2 (
    id INTEGER PRIMARY KEY, day TEXT NOT NULL, account_id INTEGER REFERENCES op_accounts,
    channel_id INTEGER REFERENCES op_channels, units INTEGER NOT NULL, unit_cents INTEGER NOT NULL,
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1,
    CHECK (channel_id IS NOT NULL OR account_id IS NOT NULL)
);
INSERT INTO op_orders_v2 (id,day,account_id,channel_id,units,unit_cents,notes,ver)
    SELECT o.id,o.day,o.account_id,a.channel_id,o.units,o.unit_cents,o.notes,o.ver
    FROM op_orders o LEFT JOIN op_accounts a ON a.id=o.account_id;
DROP TABLE op_orders;
ALTER TABLE op_orders_v2 RENAME TO op_orders;
CREATE INDEX op_orders_by_account ON op_orders(account_id,day);
CREATE INDEX op_orders_by_day ON op_orders(day DESC);
CREATE INDEX op_orders_by_channel ON op_orders(channel_id,day);

ALTER TABLE op_plans ADD COLUMN account_id INTEGER REFERENCES op_accounts;
ALTER TABLE op_plans ADD COLUMN completed_note TEXT NOT NULL DEFAULT '';
CREATE INDEX op_plans_by_account ON op_plans(account_id,status,start_date);

CREATE TABLE op_channel_sales (
    id INTEGER PRIMARY KEY, channel_id INTEGER NOT NULL REFERENCES op_channels,
    period TEXT NOT NULL, day TEXT NOT NULL, amount_cents INTEGER NOT NULL,
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1, UNIQUE(channel_id,period,day)
);
CREATE INDEX op_channel_sales_period ON op_channel_sales(channel_id,day);
PRAGMA user_version=2;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 3) {
            $db->exec(<<<'SQL'
ALTER TABLE op_activity ADD COLUMN scope_channel INTEGER;
ALTER TABLE op_activity ADD COLUMN scope_account INTEGER;
PRAGMA user_version=3;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 4) {
            $db->exec(<<<'SQL'
ALTER TABLE op_orders ADD COLUMN advance_cents INTEGER NOT NULL DEFAULT 0 CHECK (advance_cents >= 0);
ALTER TABLE op_orders ADD COLUMN recovered_cents INTEGER NOT NULL DEFAULT 0 CHECK (recovered_cents >= 0);
PRAGMA user_version=4;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 5) {
            $db->exec(<<<'SQL'
INSERT OR IGNORE INTO op_accounts(channel_id,name,kind)
    SELECT id,'AuraVigor','shop' FROM op_channels WHERE code='amazon';
INSERT OR IGNORE INTO op_accounts(channel_id,name,kind)
    SELECT id,'www.auravigornutrition.com','shop' FROM op_channels WHERE code='website';
INSERT OR IGNORE INTO op_accounts(channel_id,name,kind)
    SELECT id,'www.yohavora.com','shop' FROM op_channels WHERE code='website';
PRAGMA user_version=5;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 6) {
            $db->exec(<<<'SQL'
CREATE TABLE op_channel_sales_v6 (
    id INTEGER PRIMARY KEY, channel_id INTEGER NOT NULL REFERENCES op_channels,
    account_id INTEGER REFERENCES op_accounts,
    period TEXT NOT NULL, day TEXT NOT NULL, amount_cents INTEGER NOT NULL,
    notes TEXT NOT NULL DEFAULT '', ver INTEGER NOT NULL DEFAULT 1
);
INSERT INTO op_channel_sales_v6 (id,channel_id,period,day,amount_cents,notes,ver)
    SELECT id,channel_id,period,day,amount_cents,notes,ver FROM op_channel_sales;
DROP TABLE op_channel_sales;
ALTER TABLE op_channel_sales_v6 RENAME TO op_channel_sales;
CREATE INDEX op_channel_sales_period ON op_channel_sales(channel_id,account_id,day);
CREATE UNIQUE INDEX op_channel_sales_shared_key ON op_channel_sales(channel_id,period,day) WHERE account_id IS NULL;
CREATE UNIQUE INDEX op_channel_sales_store_key ON op_channel_sales(channel_id,account_id,period,day) WHERE account_id IS NOT NULL;
SQL);
            $shop=$db->query("SELECT a.channel_id,MIN(a.id) id
                FROM op_accounts a JOIN op_channels c ON c.id=a.channel_id
                WHERE c.code='amazon' AND a.kind='shop' GROUP BY a.channel_id HAVING COUNT(*)=1")->fetch();
            if ($shop) {
                // Only historical rows with an unambiguous Amazon store can be assigned automatically.
                foreach (['channel_sales','ads','orders','plans'] as $table) {
                    $db->prepare("UPDATE op_$table SET account_id=?,ver=ver+1 WHERE channel_id=? AND account_id IS NULL")
                        ->execute([$shop['id'],$shop['channel_id']]);
                    $db->prepare("UPDATE op_activity SET scope_channel=?,scope_account=?
                        WHERE page=? AND scope_account IS NULL
                        AND rid IN (SELECT id FROM op_$table WHERE channel_id=? AND account_id=?)")
                        ->execute([$shop['channel_id'],$shop['id'],$table,$shop['channel_id'],$shop['id']]);
                }
            }
            $db->exec('PRAGMA user_version=6');
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 7) {
            $db->exec("ALTER TABLE op_sales ADD COLUMN amount_cents INTEGER
                CHECK (amount_cents IS NULL OR (typeof(amount_cents)='integer' AND amount_cents>=0));
                PRAGMA user_version=7;");
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 8) {
            $db->exec(<<<'SQL'
CREATE TABLE op_tiktok_shared_plan_stores (
    plan_id INTEGER NOT NULL REFERENCES op_plans(id) ON DELETE CASCADE,
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    PRIMARY KEY (plan_id,account_id)
) WITHOUT ROWID;
CREATE INDEX op_tiktok_shared_plan_by_store ON op_tiktok_shared_plan_stores(account_id,plan_id);
PRAGMA user_version=8;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 9) {
            $db->exec(<<<'SQL'
CREATE TABLE op_tiktok_weekly_ad_spend (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    week_start TEXT NOT NULL CHECK(strftime('%w',week_start) IS '1'),
    amount_cents INTEGER NOT NULL CHECK(typeof(amount_cents)='integer' AND amount_cents>=0),
    ver INTEGER NOT NULL,
    PRIMARY KEY (account_id,week_start)
) WITHOUT ROWID;
PRAGMA user_version=9;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 10) {
            $db->exec(<<<'SQL'
CREATE TABLE op_tiktok_weekly_results (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    week_start TEXT NOT NULL CHECK(strftime('%w',week_start) IS '1'),
    amount_cents INTEGER CHECK(amount_cents IS NULL OR (typeof(amount_cents)='integer' AND amount_cents>=0)),
    attributed_sales_cents INTEGER CHECK(attributed_sales_cents IS NULL OR (typeof(attributed_sales_cents)='integer' AND attributed_sales_cents>=0)),
    attribution_type TEXT,
    best_video_url TEXT,
    ver INTEGER NOT NULL,
    PRIMARY KEY (account_id,week_start),
    CHECK(amount_cents IS NOT NULL OR attributed_sales_cents IS NOT NULL OR best_video_url IS NOT NULL),
    CHECK((attributed_sales_cents IS NULL AND attribution_type IS NULL)
        OR (attributed_sales_cents IS NOT NULL AND COALESCE(attribution_type IN ('shop_ads','gmv_max'),0)))
) WITHOUT ROWID;
INSERT INTO op_tiktok_weekly_results(account_id,week_start,amount_cents,ver)
    SELECT account_id,week_start,amount_cents,ver FROM op_tiktok_weekly_ad_spend;
DROP TABLE op_tiktok_weekly_ad_spend;
ALTER TABLE op_tiktok_weekly_results RENAME TO op_tiktok_weekly_ad_spend;
PRAGMA user_version=10;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 11) {
            $db->exec(<<<'SQL'
CREATE TABLE op_tiktok_weekly_results (
    account_id INTEGER NOT NULL REFERENCES op_accounts(id),
    week_start TEXT NOT NULL CHECK(strftime('%w',week_start) IS '1'),
    amount_cents INTEGER CHECK(amount_cents IS NULL OR (typeof(amount_cents)='integer' AND amount_cents>=0)),
    attributed_sales_cents INTEGER CHECK(attributed_sales_cents IS NULL OR (typeof(attributed_sales_cents)='integer' AND attributed_sales_cents>=0)),
    attribution_type TEXT,
    reported_return REAL CHECK(reported_return IS NULL OR (typeof(reported_return)='real' AND reported_return>=0)),
    reported_return_type TEXT,
    best_video_url TEXT,
    ver INTEGER NOT NULL,
    PRIMARY KEY (account_id,week_start),
    CHECK(amount_cents IS NOT NULL OR attributed_sales_cents IS NOT NULL OR reported_return IS NOT NULL OR best_video_url IS NOT NULL),
    CHECK((attributed_sales_cents IS NULL AND attribution_type IS NULL)
        OR (attributed_sales_cents IS NOT NULL AND COALESCE(attribution_type IN ('shop_ads','gmv_max'),0))),
    CHECK((reported_return IS NULL AND reported_return_type IS NULL)
        OR (reported_return IS NOT NULL AND COALESCE(reported_return_type IN ('shop_ads','gmv_max'),0)))
) WITHOUT ROWID;
INSERT INTO op_tiktok_weekly_results(account_id,week_start,amount_cents,attributed_sales_cents,attribution_type,best_video_url,ver)
    SELECT account_id,week_start,amount_cents,attributed_sales_cents,attribution_type,best_video_url,ver
    FROM op_tiktok_weekly_ad_spend;
DROP TABLE op_tiktok_weekly_ad_spend;
ALTER TABLE op_tiktok_weekly_results RENAME TO op_tiktok_weekly_ad_spend;
PRAGMA user_version=11;
SQL);
        }
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 12) {
            $db->exec(<<<'SQL'
ALTER TABLE op_plans ADD COLUMN closed_on TEXT;
INSERT OR IGNORE INTO op_tiktok_shared_plan_stores(plan_id,account_id)
    SELECT plan.id,shop.id
    FROM op_plans plan
    LEFT JOIN op_accounts owner ON owner.id=plan.account_id
    JOIN op_channels channel ON channel.id=COALESCE(plan.channel_id,owner.channel_id) AND channel.code='tiktok'
    JOIN op_accounts shop ON shop.channel_id=channel.id AND shop.kind='shop';
UPDATE op_plans
    SET channel_id=(SELECT id FROM op_channels WHERE code='tiktok'), account_id=NULL, ver=ver+1
    WHERE (account_id IS NOT NULL OR channel_id IS NULL)
    AND COALESCE(channel_id,(SELECT channel_id FROM op_accounts WHERE id=op_plans.account_id))=(SELECT id FROM op_channels WHERE code='tiktok')
    AND EXISTS (SELECT 1 FROM op_tiktok_shared_plan_stores WHERE plan_id=op_plans.id);
PRAGMA user_version=12;
SQL);
        }
        $db->exec('COMMIT');
        $ready = true;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function rec_all(string $sql, array $parameters = []): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($parameters);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function rec_one(string $sql, array $parameters = []): array
{
    return rec_all($sql,$parameters)[0] ?? [];
}

function rec_scalar(string $sql, array $parameters = []): mixed
{
    $stmt = db()->prepare($sql);
    $stmt->execute($parameters);
    return $stmt->fetchColumn();
}

function rec_month_bounds(): array
{
    return [date('Y-m-01'), date('Y-m-01', strtotime('first day of next month'))];
}

function rec_plan_start(string $period, string $day = 'today'): string
{
    $date = new DateTimeImmutable($day);
    return $period === 'month' ? $date->format('Y-m-01') : $date->modify('monday this week')->format('Y-m-d');
}

function rec_plan_end(string $period,string $start): string
{
    $first=new DateTimeImmutable($start);
    return $first->modify($period==='month' ? 'last day of this month' : '+4 days')->format('Y-m-d');
}

function rec_plan_last_period(array $plan): string
{
    $start=$plan['start_date'];
    $lastDay=$plan['status']==='open' ? date('Y-m-d') : ($plan['closed_on']??null);
    return $lastDay===null ? $start : max($start,rec_plan_start($plan['period'],$lastDay));
}

function rec_plan_range(string $period,string $start): string
{
    $first=new DateTimeImmutable($start);
    $last=new DateTimeImmutable(rec_plan_end($period,$start));
    return $first->format('Y.m.d').'–'.$last->format($first->format('Y')===$last->format('Y')?'m.d':'Y.m.d');
}

function dashboard_data(): array
{
    records_init();
    $channels=rec_all("SELECT c.id,c.name,c.code,
            (SELECT COUNT(*) FROM op_accounts a WHERE a.channel_id=c.id) account_count
            FROM op_channels c ORDER BY c.id");
    foreach ($channels as &$channel) $channel['name']=rec_channel_name($channel['name'],$channel['code']);
    unset($channel);
    $activity=rec_all("SELECT a.day,a.title,a.detail,a.page,a.scope_channel,a.scope_account,c.code channel_code
        FROM op_activity a LEFT JOIN op_channels c ON c.id=a.scope_channel
        WHERE a.page<>'progress' ORDER BY a.day DESC,a.rowid DESC LIMIT 6");
    foreach ($activity as &$item) {
        $verb=match ($item['title']) {
            'add'=>tx('新增','Added '),'edit'=>tx('更新','Updated '),default=>tx('删除','Removed '),
        };
        $item['title']=$verb.(rec_defs()[$item['page']]['singular'] ?? '');
        if ($item['page']==='warehouses') $item['detail']=rec_warehouse_name($item['detail']);
        $target = $item['page']==='channel_sales' ? 'sales' : $item['page'];
        $params = array_filter(['channel'=>$item['scope_channel'],'account'=>$item['scope_account']]);
        if ($item['page']==='channel_sales' && !$params) $target='channels';
        if (rec_account_required($target,$item['channel_code'])) {
            if ($item['page']==='sales') $params=['legacy'=>'1'];
            elseif (!isset($params['account'])) $params['legacy']='1';
        }
        $item['query']=rec_url($target,$params);
    }
    unset($item);
    return ['channels'=>$channels,'activity'=>$activity];
}

function rec_tiktok_metrics(int $accountId): array
{
    require_once __DIR__.'/tiktok-daily.php';
    records_init();
    $month=rec_month_bounds();
    return [
        'sales_units'=>tiktok_daily_total($accountId,'sales_units',$month,true),
        'ad_cents'=>tiktok_daily_total($accountId,'ad_topup_cents',$month),
        'videos'=>tiktok_daily_total($accountId,'recovered_videos',$month),
        'open_plans'=>(int)rec_scalar("SELECT COUNT(*) FROM op_plans p WHERE p.status='open' AND (
            p.account_id=? OR EXISTS (SELECT 1 FROM op_tiktok_shared_plan_stores s WHERE s.plan_id=p.id AND s.account_id=?)
        )",[$accountId,$accountId]),
    ];
}
