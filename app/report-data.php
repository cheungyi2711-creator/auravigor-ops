<?php
declare(strict_types=1);

function report_data(array $context, string $period, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    $channel = $context['channel'];
    $account = $context['account'] ?? [];
    $channelId = (int)$channel['id'];
    $accountId = (int)($account['id'] ?? 0);
    $code = $channel['code'];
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
        if (in_array($code, ['tiktok','amazon','website'], true)) {
            report_sales($code, $period, $start, $end, $accountScope, $recordScope, $params, $summary, $sections);
        }
        if ($code !== 'website') {
            report_expenses($code, $from, $until, $recordScope, $params, $summary, $sections);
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
            report_creators($code, $period, $start, $end, $accountScope, $params, $summary, $sections);
        }
        if ($code !== 'website') {
            report_plans($from, $until, $recordScope, $params, $summary, $sections);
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

function report_sales(string $code, string $period, DateTimeImmutable $start, DateTimeImmutable $end,
    string $accountScope, string $recordScope, array $params, array &$summary, array &$sections): void
{
    $volume = $code === 'tiktok';
    $shared = tx('板块共享 / 未分配','Channel-level / unassigned');
    $filters = $volume ? $accountScope : $recordScope;
    $monthlyNote = tx('月度录入只计入月报，不能按周拆分。','Monthly entries are counted in monthly reports only.');
    $query = $volume
        ? "SELECT a.name account,p.name product,p.sku,r.units,r.amount_cents,r.notes FROM op_sales r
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
    if ($volume) {
        $summary[] = [tx('店铺销量','Store units sold'),report_sum($rows,'units'),tx('件','units')];
        $recordedAmounts = array_filter(array_column($rows,'amount_cents'),static fn($amount) => $amount !== null);
        $summary[] = [tx('店铺销售额','Store revenue'),$recordedAmounts ? array_sum($recordedAmounts)/100 : null,'USD'];
        if ($period === 'month') {
            $note = tx('跨月周的销量和金额不计入本月汇总。','Weekly sales spanning two months are excluded from the monthly totals.');
        }
        $note .= ' '.tx('销售额只汇总已录入的金额。','Revenue totals include recorded amounts only.');
    } else {
        $summary[] = [tx('本期销售额','Revenue in period'),report_sum($rows,'amount_cents')/100,'USD'];
    }
    $sections[] = report_section($title,$headers,report_sale_values($rows),$formats,$note);
    if ($period === 'week') {
        $monthly = rec_all($query." AND r.period='month' AND r.day>=? AND r.day<? ORDER BY r.day,a.name,r.id",
            [...$bindings,$start->modify('first day of this month')->format('Y-m-d'),$end->format('Y-m-d')]);
        if ($monthly) {
            $sections[] = report_section(tx('月度录入参考','Monthly entries'),$headers,report_sale_values($monthly),$formats,$monthlyNote);
        }
    }
}

function report_sale_values(array $rows): array
{
    foreach ($rows as &$row) {
        if (isset($row['period'])) $row['period'] = $row['period'] === 'month' ? tx('按月','Monthly') : tx('按日','Daily');
        if (isset($row['amount_cents'])) $row['amount_cents'] /= 100;
    }
    unset($row);
    return $rows;
}

function report_expenses(string $code, string $from, string $until, string $scope, array $params,
    array &$summary, array &$sections): void
{
    $shared = tx('板块共享 / 未分配','Channel-level / unassigned');
    $params = [$shared,...$params,$from,$until];
    $rows = rec_all("SELECT COALESCE(a.name,?) account,r.day,r.amount_cents,r.notes FROM op_ads r
        LEFT JOIN op_accounts a ON a.id=r.account_id WHERE $scope AND r.day>=? AND r.day<? ORDER BY r.day,a.name,r.id",$params);
    $summary[] = [tx('本期广告充值','Ad top-ups in period'),report_sum($rows,'amount_cents')/100,'USD'];
    foreach ($rows as &$row) $row['amount_cents'] /= 100;
    unset($row);
    $sections[] = report_section(tx('广告充值明细','Ad top-ups'),
        [tx('店铺 / 账号','Store / account'),tx('日期','Date'),tx('充值金额（USD）','Amount (USD)'),tx('备注','Notes')],
        $rows,[1=>'date',2=>'usd']);

    if (!in_array($code,['tiktok','amazon'],true)) return;
    $orders = rec_all("SELECT COALESCE(a.name,?) account,r.day,r.units,r.unit_cents,(r.units*r.unit_cents) fee_cents,
        r.advance_cents,r.recovered_cents,r.notes FROM op_orders r LEFT JOIN op_accounts a ON a.id=r.account_id
        WHERE $scope AND r.day>=? AND r.day<? ORDER BY r.day,a.name,r.id",$params);
    $summary[] = [tx('本期刷单笔数','Commission orders in period'),report_sum($orders,'units'),tx('笔','orders')];
    $summary[] = [tx('刷单佣金','Commission fees'),report_sum($orders,'fee_cents')/100,'RMB'];
    $summary[] = [tx('刷单垫付','Commission advances'),report_sum($orders,'advance_cents')/100,'USD'];
    $summary[] = [tx('已收回垫资','Recovered advances'),report_sum($orders,'recovered_cents')/100,'RMB'];
    foreach ($orders as &$row) {
        foreach (['unit_cents','fee_cents','advance_cents','recovered_cents'] as $key) $row[$key] /= 100;
    }
    unset($row);
    $sections[] = report_section(tx('刷单记录明细','Commission orders'),
        [tx('店铺','Store'),tx('日期','Date'),tx('笔数','Orders'),tx('每单佣金（RMB）','Fee per order (RMB)'),
            tx('总佣金（RMB）','Total fees (RMB)'),tx('垫付（USD）','Advanced (USD)'),tx('已收回（RMB）','Recovered (RMB)'),tx('备注','Notes')],
        $orders,[1=>'date',2=>'int',3=>'rmb',4=>'rmb',5=>'usd',6=>'rmb'],
        tx('已收回金额按单据归属期间汇总，取导出时记录的金额。','Recovered amounts are grouped by the order date and reflect values at export.'));
}

function report_creators(string $code, string $period, DateTimeImmutable $start, DateTimeImmutable $end, string $scope, array $params,
    array &$summary, array &$sections): void
{
    if ($code === 'social') $scope .= " AND a.platform='instagram'";
    $from = $start->format('Y-m-d');
    $until = $end->format('Y-m-d');
    $periodParams = [...$params,$from,$until];
    $accountHeader = tx('店铺 / 账号','Store / account');
    $dateHeader = tx('日期','Date');

    $daily = rec_all("SELECT a.name account,r.day,r.connected FROM op_creator_connections r
        JOIN op_accounts a ON a.id=r.account_id WHERE $scope AND r.day>=? AND r.day<?
        UNION ALL
        SELECT a.name,r.day,SUM(r.partnered) FROM op_outreach r JOIN op_accounts a ON a.id=r.account_id
        WHERE $scope AND r.day>=? AND r.day<? AND NOT EXISTS (SELECT 1 FROM op_creator_connections n
            WHERE n.account_id=r.account_id AND n.day=r.day) GROUP BY a.id,a.name,r.day ORDER BY day,account",
        [...$periodParams,...$periodParams]);
    $contactTotal = report_sum($daily,'connected');
    $summary[] = [tx('本期新建联达人','New creator contacts'),$contactTotal,tx('人','creators')];
    $contactsTitle = $period === 'week' ? tx('本周达人建联','Weekly creator contacts') : tx('本月达人建联','Monthly creator contacts');
    $contactsNote = sprintf(tx('合计 %d 人',$contactTotal === 1 ? 'Total: %d person' : 'Total: %d people'),$contactTotal);
    $contactsSection = report_section($contactsTitle,
        [$accountHeader,$dateHeader,tx('建联人数','New contacts')],$daily,[1=>'date',2=>'int'],$contactsNote);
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
        JOIN op_creators c ON c.id=r.creator_id AND c.account_id=r.account_id LEFT JOIN op_products p ON p.id=r.product_id
        WHERE $scope";
    $collaborations = rec_all("SELECT a.name account,r.created_day,c.name creator,p.name product,r.fee_cents,r.shipped
        $collaborationScope AND r.created_day>=? AND r.created_day<? ORDER BY r.created_day,a.name,r.id",$periodParams);
    $creatorFees = report_sum($collaborations,'fee_cents');
    foreach ($collaborations as &$row) {
        $row['fee_cents'] = $row['fee_cents'] === null ? null : $row['fee_cents']/100;
        $row['shipped'] = $row['product'] === null ? null : ((int)$row['shipped'] === 1 ? tx('已寄样','Shipped') : tx('未寄样','Not shipped'));
    }
    unset($row);
    $sections[] = report_section(tx('达人合作明细','Creator collaborations'),
        [$accountHeader,tx('合作登记日期','Collaboration date'),tx('达人','Creator'),tx('寄样商品','Sample product'),
            tx('合作费用（USD）','Fee (USD)'),tx('寄样状态','Sample status')],$collaborations,[1=>'date',4=>'usd']);

    $recoveries = rec_all("SELECT a.name account,r.recovered_day,r.created_day,c.name creator,p.name product,r.videos
        $collaborationScope AND r.recovered_day>=? AND r.recovered_day<?
        UNION ALL
        SELECT a.name,r.day,NULL,NULL,NULL,SUM(r.videos) FROM op_outreach r JOIN op_accounts a ON a.id=r.account_id
        WHERE $scope AND r.day>=? AND r.day<? AND r.videos>0 GROUP BY a.id,a.name,r.day
        ORDER BY recovered_day,account,created_day,creator,product,videos",[...$periodParams,...$periodParams]);
    $summary[] = [tx('本期回收视频','Videos received in period'),report_sum($recoveries,'videos'),tx('条','videos')];
    $summary[] = [tx('本期达人合作费用','Creator collaboration fees in period'),$creatorFees/100,'USD'];
    $sections[] = report_section(tx('视频回收明细','Videos received'),
        [$accountHeader,tx('回收日期','Received date'),tx('合作登记日期','Collaboration date'),tx('达人','Creator'),
            tx('寄样商品','Sample product'),tx('回收数量','Videos received')],$recoveries,[1=>'date',2=>'date',5=>'int'],
        $legacy ? tx('历史达人日报的回收数量按日汇总列出。','Earlier outreach records are listed as daily totals.') : '');
}

function report_plans(string $from, string $until, string $scope, array $params, array &$summary, array &$sections): void
{
    $join = 'FROM op_plans r LEFT JOIN op_accounts a ON a.id=r.account_id';
    $statuses = [
        'done' => tx('已完成','Completed'),
        'open' => tx('未完成','Incomplete'),
        'missed' => tx('不可完成','Unable to complete'),
    ];
    $counts = array_fill_keys(array_keys($statuses), 0);
    foreach (['week','month'] as $type) {
        $weekly = $type === 'week';
        $end = $weekly ? '+4 days' : '+1 month';
        $finish = $weekly ? "date(r.start_date,'$end')" : "date(r.start_date,'$end','-1 day')";
        $plans = rec_all("SELECT COALESCE(a.name,?) account,r.start_date,$finish end_date,r.title,r.status,r.reason,r.completed_note
            $join WHERE $scope AND r.period=? AND r.start_date<? AND $finish>=? ORDER BY r.start_date,a.name,r.id",
            [tx('板块共享 / 未分配','Channel-level / unassigned'),...$params,$type,$until,$from]);
        foreach ($plans as &$row) {
            $status = isset($statuses[$row['status']]) ? $row['status'] : 'open';
            $counts[$status]++;
            $row['status'] = $statuses[$status];
        }
        unset($row);
        $sections[] = report_section($weekly ? tx('周计划明细','Weekly plans') : tx('月计划明细','Monthly plans'),
            [tx('店铺 / 账号','Store / account'),tx('计划开始','Plan starts'),tx('计划结束','Plan ends'),tx('计划内容','Plan details'),
                tx('状态','Status'),tx('不可完成原因','Reason if unable to complete'),tx('完成备注','Completion notes')],$plans,[1=>'date',2=>'date'],
            tx('列出与报表日期重叠的计划，状态以导出时为准。','Includes plans overlapping the reporting dates with status at export.'));
    }
    $unit = tx('项','plans');
    $summary[] = [tx('总计划数量','Total plans'),array_sum($counts),$unit];
    foreach ($statuses as $status => $label) {
        $summary[] = [$label,$counts[$status],$unit];
    }
}
