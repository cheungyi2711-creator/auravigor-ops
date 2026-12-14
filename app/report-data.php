<?php
declare(strict_types=1);

function report_data(array $context, string $period, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    $channel = $context['channel'];
    $account = $context['account'] ?? [];
    $channelId = (int)$channel['id'];
    $accountId = (int)($account['id'] ?? 0);
    $code = $channel['code'];
    $tiktok = $code === 'tiktok';
    $creators = $code === 'tiktok' || ($code === 'social' && (!$accountId || $account['platform'] === 'instagram'));

    records_init();
    if ($creators) {
        require_once __DIR__.'/creator-work.php';
        creator_init();
    }
    if ($code === 'social') {
        require_once __DIR__.'/social-posts.php';
        social_posts_init();
    }
    if ($tiktok) {
        require_once __DIR__.'/tiktok-daily.php';
        tiktok_daily_init();
    }

    $from = $start->format('Y-m-d');
    $until = $end->format('Y-m-d');
    $through = $end->modify('-1 day')->format('Y-m-d');
    $params = $accountId ? [$channelId, $accountId] : [$channelId];
    $accountScope = 'a.channel_id=?'.($accountId ? ' AND a.id=?' : '');
    $recordScope = 'COALESCE(r.channel_id,a.channel_id)=CAST(? AS INTEGER)'.($accountId ? ' AND a.id=?' : '');
    $summary = [];
    $sections = [];

    $db = db();
    $ownsSnapshot = !$db->inTransaction();
    if ($ownsSnapshot) $db->beginTransaction();
    try {
        $daily = $tiktok ? report_tiktok_daily($from, $until, $accountScope, $params, $sections) : [];
        if (in_array($code, ['tiktok','amazon','website'], true)) {
            report_sales($code, $period, $start, $end, $accountScope, $recordScope, $params, $daily, $summary, $sections);
        }
        if ($code !== 'website') {
            report_expenses($code, $from, $until, $recordScope, $params, $daily, $summary, $sections);
        }
        if ($tiktok && $period === 'week') {
            report_weekly_ad_spend($from, $through, $accountScope, $params, $summary, $sections);
        }
        if ($tiktok) {
            $published = report_tiktok_video_total($accountScope,$params,'owned_videos_published',[$from,$until]);
            $summary[] = [tx('本期自营发布视频','In-house videos published in period'),$published ?? tx('未记录','Not recorded'),tx('条','videos')];
            $summary[] = [tx('本期刷评论数','Commissioned comments in period'),report_daily_sum($daily,'commission_comments'),tx('条','comments')];
            report_refunds($from, $until, $accountScope, $params, $daily, $summary, $sections);
        }
        if ($code === 'social') {
            $posts = rec_all("SELECT a.name account,r.day,r.post_count FROM op_social_posts r
                JOIN op_accounts a ON a.id=r.account_id WHERE $accountScope
                AND a.platform IN ('facebook','instagram') AND r.day>=? AND r.day<? ORDER BY r.day,a.name",
                [...$params,$from,$until]);
            $summary[] = [tx('发帖数量','Posts published'),report_sum($posts,'post_count'),tx('条','posts')];
            $sections[] = report_section(tx('每日发帖','Daily posts'),
                [tx('平台','Platform'),tx('日期','Date'),tx('发帖数','Posts')],$posts,[1=>'date',2=>'int']);
        }
        if ($creators) {
            report_creators($code, $period, $start, $end, $accountScope, $params, $daily, $summary, $sections);
        }
        if ($code !== 'website') {
            report_plans($from, $until, $channelId, $accountId, $tiktok, $summary, $sections);
        }
        if ($ownsSnapshot) $db->commit();
    } catch (Throwable $error) {
        if ($ownsSnapshot) $db->rollBack();
        throw $error;
    }

    array_unshift($sections, report_section(tx('汇总','Summary'),
        [tx('指标','Metric'),tx('数值','Value'),tx('单位','Unit')],$summary));
    return [
        'title'=>$period === 'week' ? tx('运营周报','Weekly operations report') : tx('运营月报','Monthly operations report'),
        'scope'=>workspace_channel_name($channel).($accountId ? ' / '.$account['name'] : ''),
        'from'=>$from, 'through'=>$through, 'sections'=>$sections,
    ];
}

function report_section(string $title, array $headers, array $rows, array $formats = [], string $note = ''): array
{
    return ['title'=>$title,'headers'=>$headers,'rows'=>array_map('array_values',$rows),'formats'=>$formats,'note'=>$note];
}

function report_sum(array $rows, string $column): int
{
    return (int)array_sum(array_column($rows,$column));
}

function report_weekly_ad_spend(string $monday, string $sunday, string $scope, array $params, array &$summary, array &$sections): void
{
    $rows = rec_all("SELECT a.name,s.amount_cents,s.reported_return,s.reported_return_type,
        s.attributed_sales_cents,s.attribution_type,s.best_video_url FROM op_accounts a
        LEFT JOIN op_tiktok_weekly_ad_spend s ON s.account_id=a.id AND s.week_start=?
        WHERE $scope AND a.kind='shop' ORDER BY a.id",[$monday,...$params]);
    $pending = tx('待补录','Pending entry');
    $spend = array_column($rows,'amount_cents');
    $spendTotal = $spend && !in_array(null,$spend,true) ? array_sum($spend)/100 : $pending;
    $summary[] = [tx('本周广告消耗','Weekly ad spend'),$spendTotal,'USD'];
    $details = [];
    $videos = [];
    $usedLegacy = false;
    foreach ($rows as $row) {
        $storeSpend = $row['amount_cents'];
        $return = $row['reported_return'];
        $type = $row['reported_return_type'];
        $legacy = $return===null && $row['attribution_type']!==null && $row['attributed_sales_cents']!==null && $storeSpend>0;
        if ($legacy) {
            $return = round($row['attributed_sales_cents']/$storeSpend,2);
            $type = $row['attribution_type'];
            $usedLegacy = true;
        }
        $label = match ($type) {'shop_ads'=>'Shop Ads ROAS','gmv_max'=>'GMV Max ROI',default=>'ROI / ROAS'};
        if ($legacy) $label .= tx('（历史换算）',' (historical calculation)');
        if (count($rows)===1) $summary[] = [$label,$return ?? $pending,'×'];
        $status = $storeSpend===null && $return===null ? $pending
            : ($storeSpend===null || $return===null ? tx('部分录入','Partially recorded') : tx('已录入','Recorded'));
        $details[] = [$row['name'],$monday,$sunday,$storeSpend===null ? null : $storeSpend/100,
            $label,$return ?? $pending,$status];
        if (!empty($row['best_video_url'])) $videos[] = [$row['name'],$row['best_video_url']];
    }
    $note = tx('ROI 和 ROAS 按店铺列出，采用 ADS 报表中的数值。','ROI and ROAS use the ADS report values for each store.');
    if ($usedLegacy) $note .= ' '.tx('历史换算取自先前录入的 ADS 销售额和消耗。','Historical calculations use previously recorded ADS revenue and spend.');
    $sections[] = report_section(tx('广告消耗明细','Ad spend details'),
        [tx('店铺','Store'),tx('周一','Monday'),tx('周日','Sunday'),tx('广告消耗（USD）','Ad spend (USD)'),
            tx('ADS 指标','ADS metric'),tx('回报（倍）','Return (×)'),tx('录入状态','Entry status')],
        $details,[1=>'date',2=>'date',3=>'usd',5=>'ratio'],$note);
    if ($videos) {
        $sections[] = report_section(tx('本周最佳视频','Best video of the week'),
            [tx('店铺','Store'),tx('视频链接','Video link')],$videos);
    }
}

function report_tiktok_daily(string $from, string $until, string $scope, array $params, array &$sections): array
{
    $rows = rec_all("SELECT a.name account,r.day,r.sales_units,r.sales_amount_cents,r.has_refunds,r.owned_videos_published,r.recovered_videos,
        r.connected_creators,r.commission_orders,r.commission_comments,r.ad_topup_cents,a.id account_id FROM op_tiktok_daily_records r
        JOIN op_accounts a ON a.id=r.account_id WHERE $scope AND r.day>=? AND r.day<? ORDER BY r.day,a.name,a.id",
        [...$params,$from,$until]);
    $rows=tiktok_video_effective_daily_rows($rows);
    $daily = [];
    foreach ($rows as &$row) {
        $daily[$row['account_id']][$row['day']] = $row;
        unset($row['account_id']);
        foreach (['sales_amount_cents','ad_topup_cents'] as $column) {
            if ($row[$column]!==null) $row[$column] /= 100;
        }
        if ($row['has_refunds']!==null) $row['has_refunds'] = $row['has_refunds'] ? tx('有','Yes') : tx('无','No');
    }
    unset($row);
    $sections[] = report_section(tx('TikTok 每日记录','TikTok daily records'),
        [tx('店铺','Store'),tx('日期','Date'),tx('销量（件）','Units sold'),tx('销售额（USD）','Sales (USD)'),
            tx('有退款','Refunds'),tx('自营发布视频','In-house videos published'),
            tx('达人发布视频','Creator videos published'),
            tx('建联达人','Creator contacts'),tx('刷单数','Commission orders'),tx('刷评论数','Commissioned comments'),
            tx('广告充值（USD）','Ad top-up (USD)')],
        $rows,[1=>'date',2=>'int',3=>'usd',5=>'int',6=>'int',7=>'int',8=>'int',9=>'int',10=>'usd'],
        tx('已填写的数据用于当天汇总。有对应店铺明细的空项沿用明细。自营发布视频留空表示未记录。',
            'Daily totals use the values entered here. Blank fields use store details where available. A blank in-house video count means no count was recorded.'));
    $weekly=rec_all("SELECT a.name AS account,r.week_start,date(r.week_start,'+6 days') AS week_end,
        r.recovered_videos,r.owned_videos_published,a.id AS account_id,date(r.week_start,'+7 days') AS until_day
        FROM op_tiktok_weekly_video_totals r JOIN op_accounts a ON a.id=r.account_id
        WHERE $scope AND r.week_start>=? AND date(r.week_start,'+7 days')<=? ORDER BY r.week_start,a.id",[...$params,$from,$until]);
    if ($weekly) {
        foreach ($weekly as &$row) {
            $bounds=[$row['week_start'],$row['until_day']];
            foreach (['recovered_videos','owned_videos_published'] as $metric) {
                $row[$metric] = tiktok_video_period_total((int)$row['account_id'],$metric,$bounds);
            }
            unset($row['account_id'],$row['until_day']);
        }
        unset($row);
        $sections[]=report_section(tx('视频发布周合计','Weekly video publishing totals'),
            [tx('店铺','Store'),tx('周一','Monday'),tx('周日','Sunday'),tx('达人发布视频','Creator videos published'),tx('自营视频发布','In-house videos published')],
            $weekly,[1=>'date',2=>'date',3=>'int',4=>'int'],
            tx('已补录的周合计优先，其余数量按日报和视频明细汇总。','Saved weekly counts take precedence. Other counts come from daily records and video details.'));
    }
    return $daily;
}

function report_tiktok_video_total(string $scope,array $params,string $metric,array $bounds): ?int
{
    $total=null;
    foreach (rec_all("SELECT a.id FROM op_accounts a WHERE $scope",$params) as $account) {
        $count=tiktok_video_period_total((int)$account['id'],$metric,$bounds);
        if ($count!==null) $total=($total??0)+$count;
    }
    return $total;
}

function report_refunds(string $from, string $until, string $scope, array $params, array $daily, array &$summary, array &$sections): void
{
    $rows = rec_all("SELECT a.name,r.day,p.name product,p.sku,r.amount_cents FROM op_tiktok_daily_refunds r
        JOIN op_accounts a ON a.id=r.account_id
        JOIN op_products p ON p.id=r.product_id AND p.account_id=r.account_id
        JOIN op_tiktok_daily_records d ON d.account_id=r.account_id AND d.day=r.day
        WHERE $scope AND r.day>=? AND r.day<? AND d.has_refunds=1 ORDER BY r.day,a.name,p.name,p.id",
        [...$params,$from,$until]);
    $recorded = $rows || report_daily_sum($daily,'has_refunds',null)!==null;
    $summary[] = [tx('本期退款金额','Refunds in period'),$recorded ? report_sum($rows,'amount_cents')/100 : tx('未记录','Not recorded'),'USD'];
    foreach ($rows as &$row) $row['amount_cents'] /= 100;
    unset($row);
    $sections[] = report_section(tx('商品退款明细','Product refunds'),
        [tx('店铺','Store'),tx('日期','Date'),tx('商品','Product'),'SKU',tx('退款金额（USD）','Refund amount (USD)')],
        $rows,[1=>'date',4=>'usd'],
        tx('仅汇总已登记的退款，旧空白记录留空。','Totals include recorded refunds only. Earlier blank records remain unrecorded.'));
}

function report_daily_sum(array $daily, string $metric, ?int $empty = 0): ?int
{
    $total = $empty;
    foreach ($daily as $days) {
        foreach ($days as $row) {
            if (isset($row[$metric])) $total = ($total ?? 0) + (int)$row[$metric];
        }
    }
    return $total;
}

function report_total_with_daily(array $details, array $daily, string $column, string $metric, string $dayColumn = 'day'): int
{
    $total = report_daily_sum($daily,$metric);
    foreach ($details as $row) {
        if (!isset($daily[$row['account_id']][$row[$dayColumn]][$metric])) $total += (int)$row[$column];
    }
    return $total;
}

function report_sales(string $code, string $period, DateTimeImmutable $start, DateTimeImmutable $end,
    string $accountScope, string $recordScope, array $params, array $daily, array &$summary, array &$sections): void
{
    $volume = $code === 'tiktok';
    $shared = tx('板块共享 / 未分配','Channel-level / unassigned');
    $filters = $volume ? $accountScope : $recordScope;
    $monthlyNote = tx('月度录入只计入月报，不能按周拆分。','Monthly entries are counted in monthly reports only.');
    $query = $volume
        ? "SELECT a.name account,p.name product,p.sku,r.units,r.amount_cents,r.notes,a.id account_id,r.day,r.period FROM op_sales r
             JOIN op_products p ON p.id=r.product_id JOIN op_accounts a ON a.id=p.account_id WHERE $filters"
        : "SELECT COALESCE(a.name,?) account,r.day,r.period,r.amount_cents,r.notes FROM op_channel_sales r
             LEFT JOIN op_accounts a ON a.id=r.account_id WHERE $filters";
    $bindings = $volume ? $params : [$shared,...$params];
    $from = $start->format('Y-m-d');
    $until = $end->format('Y-m-d');
    $bounds = [...$bindings,$from,$until];
    $periodFilter = '';
    if ($period === 'week') {
        $periodFilter = $volume ? " AND (r.period='day' OR (r.period='week' AND r.day=?))" : " AND r.period='day'";
        if ($volume) $bounds[] = $from;
    } elseif ($volume) {
        $periodFilter = " AND (r.period<>'week' OR date(r.day,'+6 days')<?)";
        $bounds[] = $until;
    }
    $rows = rec_all($query.' AND r.day>=? AND r.day<?'.$periodFilter.' ORDER BY r.day,a.name,r.id',$bounds);
    $scopeHeader = tx('店铺 / 网站','Store / site');
    $amountHeader = tx('销售额（USD）','Revenue (USD)');
    $headers = $volume
        ? [$scopeHeader,tx('商品','Product'),'SKU',tx('销量（件）','Units sold'),$amountHeader,tx('备注','Notes')]
        : [$scopeHeader,tx('记录日期','Record date'),tx('粒度','Frequency'),$amountHeader,tx('备注','Notes')];
    $formats = $volume ? [3=>'int',4=>'usd'] : [1=>'date',3=>'usd'];
    $title = $volume ? tx('商品销量明细','Product sales') : tx('销售额明细','Sales revenue');
    $note = $period === 'week' ? $monthlyNote : '';
    $undated = [];
    if ($volume) {
        $dailyUnits = report_daily_sum($daily,'sales_units',null);
        $units = $dailyUnits ?? 0;
        $cents = report_daily_sum($daily,'sales_amount_cents',null);
        $hasDailySales = $dailyUnits!==null || $cents!==null;
        $detailRows = [];
        foreach ($rows as $row) {
            $days = $daily[$row['account_id']] ?? [];
            [$unitsCovered,$revenueCovered] = report_sales_daily_coverage($row,$days);
            if (!$unitsCovered) $units += (int)$row['units'];
            if (!$revenueCovered && $row['amount_cents']!==null) $cents = ($cents ?? 0) + (int)$row['amount_cents'];
            if ($row['period']!=='day' && ($unitsCovered || ($revenueCovered && $row['amount_cents']!==null))) {
                $covered = [];
                if ($unitsCovered) $covered[] = tx('销量','Units sold');
                if ($revenueCovered && $row['amount_cents']!==null) $covered[] = tx('销售额','Revenue');
                $row['covered'] = implode(' / ',$covered);
                $undated[] = $row;
                continue;
            }
            $detailRows[] = $row;
        }
        $rows = $detailRows;
        $summary[] = [tx('店铺销量','Store units sold'),$units,tx('件','units')];
        $summary[] = [tx('店铺销售额','Store revenue'),$cents===null ? null : $cents/100,'USD'];
        if ($period === 'month') {
            $note = tx('跨月周的销量和金额不计入本月汇总。','Weekly sales spanning two months are excluded from the monthly totals.');
        }
        $note .= ' '.tx('销售额只汇总已录入的金额。','Revenue totals include recorded amounts only.');
        if ($hasDailySales) $note .= ' '.tx('每日记录已填的销量和销售额分别优先用于同日汇总。商品明细保留原数据。',
            'Entered daily units and revenue each take precedence in the totals for that date. Original product details remain visible.');
    } else {
        $summary[] = [tx('本期销售额','Revenue in period'),report_sum($rows,'amount_cents')/100,'USD'];
    }
    $sections[] = report_section($title,$headers,report_sale_values($rows),$formats,$note);
    if ($undated) {
        $sections[] = report_section(tx('周期销量参考','Period sales reference'),[...$headers,tx('仅供参考的项目','Reference-only values')],
            report_sale_values($undated),$formats,
            tx('有重叠的旧周期记录保留原值，标为仅供参考的项目未计入对应汇总。',
                'Original period entries remain visible. Values marked reference-only are excluded from their respective totals.'));
    }
    if ($period === 'week') {
        $monthly = rec_all($query." AND r.period='month' AND r.day>=? AND r.day<? ORDER BY r.day,a.name,r.id",
            [...$bindings,$start->modify('first day of this month')->format('Y-m-d'),$end->format('Y-m-d')]);
        if ($monthly) {
            $sections[] = report_section(tx('月度录入参考','Monthly entries'),$headers,report_sale_values($monthly),$formats,$monthlyNote);
        }
    }
}

function report_sales_daily_coverage(array $sale, array $days): array
{
    $day = $sale['day'];
    if ($sale['period']==='day') {
        return [isset($days[$day]['sales_units']),isset($days[$day]['sales_amount_cents'])];
    }
    if (!$days) return [false,false];
    $until = (new DateTimeImmutable($day))->modify($sale['period']==='week' ? '+1 week' : 'first day of next month')->format('Y-m-d');
    $unitsCovered = false;
    $revenueCovered = false;
    foreach ($days as $date=>$row) {
        if ($date>=$day && $date<$until) {
            $unitsCovered = $unitsCovered || isset($row['sales_units']);
            $revenueCovered = $revenueCovered || isset($row['sales_amount_cents']);
            if ($unitsCovered && $revenueCovered) break;
        }
    }
    return [$unitsCovered,$revenueCovered];
}

function report_sale_values(array $rows): array
{
    foreach ($rows as &$row) {
        if (isset($row['product'])) {
            unset($row['account_id'],$row['day'],$row['period']);
        } elseif (isset($row['period'])) {
            $row['period'] = $row['period'] === 'month' ? tx('按月','Monthly') : tx('按日','Daily');
        }
        if (isset($row['amount_cents'])) $row['amount_cents'] /= 100;
    }
    unset($row);
    return $rows;
}

function report_expenses(string $code, string $from, string $until, string $scope, array $params,
    array $daily, array &$summary, array &$sections): void
{
    $shared = tx('板块共享 / 未分配','Channel-level / unassigned');
    $params = [$shared,...$params,$from,$until];
    $rows = rec_all("SELECT COALESCE(a.name,?) account,r.day,r.amount_cents,r.notes,a.id account_id FROM op_ads r
        LEFT JOIN op_accounts a ON a.id=r.account_id WHERE $scope AND r.day>=? AND r.day<? ORDER BY r.day,a.name,r.id",$params);
    $tiktok = $code === 'tiktok';
    $topups = report_total_with_daily($rows,$daily,'amount_cents','ad_topup_cents');
    $summary[] = [tx('本期广告充值','Ad top-ups in period'),$topups/100,'USD'];
    foreach ($rows as &$row) {
        $row['amount_cents'] /= 100;
        if ($tiktok) {
            $row['source'] = isset($daily[$row['account_id']][$row['day']]['ad_topup_cents'])
                ? tx('原明细（日报优先）','Detail superseded by daily record')
                : tx('广告充值明细','Ad top-up detail');
        }
        unset($row['account_id']);
    }
    unset($row);
    $headers = [tx('店铺 / 账号','Store / account'),tx('日期','Date'),tx('充值金额（USD）','Amount (USD)'),tx('备注','Notes')];
    $note = '';
    if ($tiktok) {
        $headers[] = tx('来源','Source');
        foreach ($daily as $days) {
            foreach ($days as $record) {
                if (isset($record['ad_topup_cents'])) {
                    $rows[] = ['account'=>$record['account'],'day'=>$record['day'],
                        'amount_cents'=>$record['ad_topup_cents']/100,'notes'=>'','source'=>tx('每日记录','Daily record')];
                }
            }
        }
        usort($rows,static fn(array $a,array $b): int => [$a['day'],$a['account']] <=> [$b['day'],$b['account']]);
        $note = tx('同店同日填了日报充值金额时，汇总采用日报金额。原充值明细保留供查阅。','When a daily top-up is entered, the summary uses it for that store and date. Original entries are shown for reference.');
    }
    $sections[] = report_section(tx('广告充值明细','Ad top-ups'),$headers,$rows,[1=>'date',2=>'usd'],$note);

    if (!in_array($code,['tiktok','amazon'],true)) return;
    $orders = rec_all("SELECT COALESCE(a.name,?) account,r.day,r.units,r.unit_cents,(r.units*r.unit_cents) fee_cents,
        r.advance_cents,r.recovered_cents,r.notes,a.id account_id FROM op_orders r LEFT JOIN op_accounts a ON a.id=r.account_id
        WHERE $scope AND r.day>=? AND r.day<? ORDER BY r.day,a.name,r.id",$params);
    $summary[] = [tx('本期刷单笔数','Commission orders in period'),report_total_with_daily($orders,$daily,'units','commission_orders'),tx('笔','orders')];
    $summary[] = [tx('刷单佣金','Commission fees'),report_sum($orders,'fee_cents')/100,'RMB'];
    $summary[] = [tx('刷单垫付','Commission advances'),report_sum($orders,'advance_cents')/100,'USD'];
    $summary[] = [tx('已收回垫资','Recovered advances'),report_sum($orders,'recovered_cents')/100,'RMB'];
    foreach ($orders as &$row) {
        foreach (['unit_cents','fee_cents','advance_cents','recovered_cents'] as $key) $row[$key] /= 100;
        unset($row['account_id']);
    }
    unset($row);
    $sections[] = report_section(tx('刷单记录明细','Commission orders'),
        [tx('店铺','Store'),tx('日期','Date'),tx('笔数','Orders'),tx('每单佣金（RMB）','Fee per order (RMB)'),
            tx('总佣金（RMB）','Total fees (RMB)'),tx('垫付（USD）','Advanced (USD)'),tx('已收回（RMB）','Recovered (RMB)'),tx('备注','Notes')],
        $orders,[1=>'date',2=>'int',3=>'rmb',4=>'rmb',5=>'usd',6=>'rmb'],
        tx('已收回金额按单据归属期间汇总，取导出时记录的金额。','Recovered amounts are grouped by the order date and reflect values at export.'));
}

function report_creators(string $code, string $period, DateTimeImmutable $start, DateTimeImmutable $end, string $scope, array $params,
    array $daily, array &$summary, array &$sections): void
{
    if ($code === 'social') $scope .= " AND a.platform='instagram'";
    $from = $start->format('Y-m-d');
    $until = $end->format('Y-m-d');
    $periodParams = [...$params,$from,$until];
    $accountHeader = tx('店铺 / 账号','Store / account');
    $dateHeader = tx('日期','Date');

    $contacts = rec_all("SELECT a.name account,r.day,r.connected,a.id account_id FROM op_creator_connections r
        JOIN op_accounts a ON a.id=r.account_id WHERE $scope AND r.day>=? AND r.day<?
        UNION ALL
        SELECT a.name,r.day,SUM(r.partnered),a.id FROM op_outreach r JOIN op_accounts a ON a.id=r.account_id
        WHERE $scope AND r.day>=? AND r.day<? AND NOT EXISTS (SELECT 1 FROM op_creator_connections n
            WHERE n.account_id=r.account_id AND n.day=r.day) GROUP BY a.id,a.name,r.day ORDER BY day,account",
        [...$periodParams,...$periodParams]);
    $contacts = report_contacts_with_daily($contacts,$daily);
    $contactTotal = report_sum($contacts,'connected');
    $summary[] = [tx('本期新建联达人','New creator contacts'),$contactTotal,tx('人','creators')];
    $contactsTitle = $period === 'week' ? tx('本周达人建联','Weekly creator contacts') : tx('本月达人建联','Monthly creator contacts');
    $contactsNote = sprintf(tx('合计 %d 人',$contactTotal === 1 ? 'Total: %d person' : 'Total: %d people'),$contactTotal);
    $contactsSection = report_section($contactsTitle,
        [$accountHeader,$dateHeader,tx('建联人数','New contacts')],$contacts,[1=>'date',2=>'int'],$contactsNote);
    $contactsSection['keepTogether'] = true;
    $sections[] = $contactsSection;

    $legacy = rec_all("SELECT a.name account,r.day,r.contacted,r.partnered,r.paid,r.notes FROM op_outreach r
        JOIN op_accounts a ON a.id=r.account_id WHERE $scope AND r.day>=? AND r.day<? ORDER BY r.day,a.name,r.id",$periodParams);
    if ($legacy) {
        $paymentLabels = rec_defs()['outreach']['fields']['paid']['choices'];
        foreach ($legacy as &$row) $row['paid'] = $paymentLabels[$row['paid']] ?? $row['paid'];
        unset($row);
        $sections[] = report_section(tx('历史达人日报','Historical outreach'),[$accountHeader,$dateHeader,
            tx('寻找达人数','Contacted'),tx('新建合作数','New partnerships'),tx('付费状态','Payment status'),tx('备注','Notes')],
            $legacy,[1=>'date',2=>'int',3=>'int'],
            tx('已有同日新建联记录时，建联合计采用新记录。','New daily contact records take precedence for contact totals.'));
    }

    $collaborationScope = "FROM op_creator_collaborations r JOIN op_accounts a ON a.id=r.account_id
        LEFT JOIN op_creators c ON c.id=r.creator_id AND c.account_id=r.account_id
        WHERE $scope";
    $sampleNames=creator_sample_product_names_sql('r');
    $collaborations = rec_all("SELECT a.name account,r.created_day,COALESCE(r.contact_handle,c.name) creator,$sampleNames AS product,r.fee_cents,r.fee_currency,r.shipped,
        r.deal_no,r.agreed_videos
        $collaborationScope AND r.created_day>=? AND r.created_day<? ORDER BY r.created_day,a.name,r.id",$periodParams);
    $creatorFees = ['USD'=>0,'CNY'=>0];
    foreach ($collaborations as $row) $creatorFees[$row['fee_currency']] += (int)$row['fee_cents'];
    $creatorFees = array_filter($creatorFees) ?: ['USD'=>0];
    $feeUnits = ['USD'=>'USD','CNY'=>'RMB'];
    $feeHeaders = ['USD'=>tx('合作费用（USD）','Fee (USD)'),'CNY'=>tx('合作费用（RMB）','Fee (RMB)')];
    $headers = [$accountHeader,tx('合作登记日期','Collaboration date'),tx('达人','Creator'),tx('寄样商品','Sample product')];
    $formats = [1=>'date'];
    if ($code==='tiktok') {
        $summary[]=[tx('本期追加合作','Repeat collaborations'),count(array_filter($collaborations,static fn($row)=>$row['deal_no']>1)),tx('次','deals')];
        $headers[]=tx('第几次合作','Deal no.');
        $headers[]=tx('约定视频数','Agreed videos');
        $formats+=[4=>'int',5=>'int'];
    }
    foreach ($creatorFees as $currency=>$_) {
        $formats[count($headers)] = strtolower($feeUnits[$currency]);
        $headers[] = $feeHeaders[$currency];
    }
    $headers[] = tx('寄样状态','Sample status');
    $collaborationRows = [];
    foreach ($collaborations as $row) {
        $values = [$row['account'],$row['created_day'],$row['creator'],$row['product']];
        if ($code==='tiktok') array_push($values,$row['deal_no'],$row['agreed_videos']);
        foreach ($creatorFees as $currency=>$_) {
            $values[] = $row['fee_currency']===$currency && $row['fee_cents']!==null ? $row['fee_cents']/100 : null;
        }
        $values[] = $row['product'] === null ? null : ((int)$row['shipped'] === 1 ? tx('已寄样','Shipped') : tx('未寄样','Not shipped'));
        $collaborationRows[] = $values;
    }
    $sections[] = report_section(tx('达人合作明细','Creator collaborations'),$headers,$collaborationRows,$formats);

    $publicationScope=str_replace('op_creator_collaborations','op_creator_publications',$collaborationScope);
    $recoveries = rec_all("SELECT a.name account,r.recovered_day,r.created_day,COALESCE(r.contact_handle,c.name) creator,$sampleNames AS product,r.videos,a.id account_id
        $publicationScope AND r.recovered_day>=? AND r.recovered_day<?
        UNION ALL
        SELECT a.name,r.day,NULL,NULL,NULL,SUM(r.videos),a.id FROM op_outreach r JOIN op_accounts a ON a.id=r.account_id
        WHERE $scope AND r.day>=? AND r.day<? AND r.videos>0 GROUP BY a.id,a.name,r.day".
        ($code==='tiktok' ? " UNION ALL SELECT a.name,r.published_day || CASE WHEN r.published_time IS NOT NULL THEN ' ' || r.published_time ELSE '' END,
            NULL,'@' || r.handle,p.name,r.units,a.id FROM op_tiktok_video_publications r JOIN op_accounts a ON a.id=r.account_id
            JOIN op_products p ON p.id=r.product_id WHERE $scope AND r.published_day>=? AND r.published_day<? AND r.deleted=0" : '').
        ' ORDER BY recovered_day,account,created_day,creator,product,videos',
        $code==='tiktok' ? [...$periodParams,...$periodParams,...$periodParams] : [...$periodParams,...$periodParams]);
    $published=$code==='tiktok' ? report_tiktok_video_total($scope,$params,'recovered_videos',[$from,$until])
        : report_total_with_daily($recoveries,$daily,'videos','recovered_videos','recovered_day');
    $summary[] = [tx('本期达人发布视频','Creator videos published in period'),$published??tx('待补每日数量','Daily counts needed'),tx('条','videos')];
    foreach ($recoveries as &$row) unset($row['account_id']);
    unset($row);
    foreach ($creatorFees as $currency=>$cents) {
        $label = tx('本期达人合作费用','Creator collaboration fees in period');
        $unit = $feeUnits[$currency];
        if (count($creatorFees)>1) $label .= tx('（'.$unit.'）',' ('.$unit.')');
        $summary[] = [$label,$cents/100,$unit];
    }
    $publicationRows=array_map(static fn(array $row): array => [$row['creator'],substr($row['recovered_day'],0,10),$row['product'],$row['videos']],$recoveries);
    $sections[] = report_section(tx('达人发布视频明细','Creator video publishing details'),
        [tx('达人','Creator'),tx('发布日期','Publication date'),tx('寄样商品','Sample product'),tx('发布数量','Videos published')],$publicationRows,[1=>'date',3=>'int'],
        $legacy ? tx('历史达人日报的视频发布数量按日汇总列出。','Earlier outreach counts are listed as daily totals.') : '');
}

function report_contacts_with_daily(array $contacts, array $daily): array
{
    $rows = [];
    foreach ($contacts as $row) {
        if (isset($daily[$row['account_id']][$row['day']]['connected_creators'])) continue;
        unset($row['account_id']);
        $rows[] = $row;
    }
    foreach ($daily as $days) {
        foreach ($days as $row) {
            if (isset($row['connected_creators'])) {
                $rows[] = ['account'=>$row['account'],'day'=>$row['day'],'connected'=>$row['connected_creators']];
            }
        }
    }
    usort($rows,static fn(array $a,array $b): int => [$a['day'],$a['account']] <=> [$b['day'],$b['account']]);
    return $rows;
}

function report_plans(string $from, string $until, int $channelId, int $accountId, bool $tiktok, array &$summary, array &$sections): void
{
    $join = 'FROM op_plans r LEFT JOIN op_accounts a ON a.id=r.account_id';
    $scope = 'COALESCE(r.channel_id,a.channel_id)=CAST(? AS INTEGER)';
    $params = [$channelId];
    $membership = 'SELECT 1 FROM op_tiktok_shared_plan_stores s WHERE s.plan_id=r.id';
    if ($accountId) {
        $scope .= $tiktok ? " AND (a.id=? OR (r.account_id IS NULL AND EXISTS ($membership AND s.account_id=?)))" : ' AND a.id=?';
        $params[] = $accountId;
        if ($tiktok) $params[] = $accountId;
    }
    $ownershipFields = $tiktok ? ",r.account_id,(r.account_id IS NULL AND EXISTS ($membership)) AS is_shared" : '';
    $statuses = [
        'done' => tx('已完成','Completed'),
        'open' => tx('未完成','Incomplete'),
        'missed' => tx('不可完成','Unable to complete'),
    ];
    $counts = array_fill_keys(array_keys($statuses), 0);
    $ownershipLabels = [
        'single'=>tx('单店计划','Single-store plans'),
        'shared'=>tx('两店共同计划','Shared plans for both stores'),
        'unassigned'=>tx('未分配计划','Unassigned plans'),
    ];
    $ownershipCounts = array_fill_keys(array_keys($ownershipLabels), 0);
    $lastReportDay = (new DateTimeImmutable($until))->modify('-1 day')->format('Y-m-d');
    foreach (['week','month'] as $type) {
        $weekly = $type === 'week';
        $firstReportPeriod = rec_plan_start($type,$from);
        $lastReportPeriod = rec_plan_start($type,$lastReportDay);
        $candidates = rec_all("SELECT COALESCE(a.name,?) account,r.start_date,NULL end_date,r.title,r.status,r.reason,r.completed_note,
            r.period,r.closed_on$ownershipFields
            $join WHERE $scope AND r.period=? AND r.start_date<?
            AND (r.start_date>=? OR r.status='open' OR r.closed_on>=?) ORDER BY r.start_date,a.name,r.id",
            [tx('板块共享 / 未分配','Channel-level / unassigned'),...$params,$type,$until,$firstReportPeriod,$firstReportPeriod]);
        $plans=[];
        foreach ($candidates as $row) {
            $start=min(rec_plan_last_period($row),$lastReportPeriod);
            $end=rec_plan_end($type,$start);
            if ($end<$from) continue;
            $row['start_date']=$start;
            $row['end_date']=$end;
            unset($row['period'],$row['closed_on']);
            $status = isset($statuses[$row['status']]) ? $row['status'] : 'open';
            $counts[$status]++;
            $row['status'] = $statuses[$status];
            if ($tiktok) {
                $owner = $row['is_shared'] ? 'shared' : ($row['account_id'] ? 'single' : 'unassigned');
                $ownershipCounts[$owner]++;
                $row['account'] = $owner === 'single' ? $row['account'].' · '.tx('单店计划','Single-store plan') : $ownershipLabels[$owner];
                unset($row['account_id'],$row['is_shared']);
            }
            $plans[]=$row;
        }
        $sections[] = report_section($weekly ? tx('周计划明细','Weekly plans') : tx('月计划明细','Monthly plans'),
            [$tiktok ? tx('计划归属','Plan ownership') : tx('店铺 / 账号','Store / account'),tx('计划开始','Plan starts'),tx('计划结束','Plan ends'),tx('计划内容','Plan details'),
                tx('状态','Status'),tx('不可完成原因','Reason if unable to complete'),tx('完成备注','Completion notes')],$plans,[1=>'date',2=>'date'],
            tx('列出与报表日期重叠的计划，状态以导出时为准。','Includes plans overlapping the reporting dates with status at export.'));
    }
    $unit = tx('项','plans');
    $summary[] = [tx('总计划数量','Total plans'),array_sum($counts),$unit];
    if ($tiktok) {
        foreach ($ownershipLabels as $owner=>$label) {
            if ($owner==='shared' || $ownershipCounts[$owner]>0) $summary[] = [$label,$ownershipCounts[$owner],$unit];
        }
    }
    foreach ($statuses as $status => $label) {
        $summary[] = [$label,$counts[$status],$unit];
    }
}
