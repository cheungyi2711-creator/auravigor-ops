<?php
declare(strict_types=1);

require_once __DIR__.'/tiktok-video-totals.php';

function tiktok_ad_spend_context(): array
{
    records_init();
    $account=rec_one("SELECT a.id,a.name,a.channel_id FROM op_accounts a
        JOIN op_channels c ON c.id=a.channel_id WHERE a.id=? AND a.channel_id=? AND c.code='tiktok' AND a.kind='shop'",
        [rec_unsigned($_GET['account']??''),rec_unsigned($_GET['channel']??'')]);
    if (!$account) return [[],[],tx('请先进入一个 TikTok 店铺。','Open a TikTok store first.')];
    return [['channel'=>(int)$account['channel_id'],'account'=>(int)$account['id']],$account,null];
}

function tiktok_ad_spend_selected_week(): DateTimeImmutable
{
    $thisMonday=new DateTimeImmutable('monday this week');
    if (!isset($_GET['date'])) return $thisMonday->modify('-1 week');
    $date=rec_parse_field(['label'=>tx('日期','Date'),'type'=>'date','required'=>true],$_GET['date']);
    $week=new DateTimeImmutable(rec_plan_start('week',$date));
    if ($week >= $thisMonday) {
        throw new DomainException(tx('请选择已经结束的一周。','Select a completed week.'));
    }
    return $week;
}

function tiktok_ad_spend_find(int $accountId,string $weekStart): array
{
    return rec_one('SELECT * FROM op_tiktok_weekly_ad_spend WHERE account_id=? AND week_start=?',
        [$accountId,$weekStart]);
}

function tiktok_ad_spend_stale(): DomainException
{
    return new DomainException(tx('记录已变更，请重新打开这周再操作。','The record changed. Reopen this week before continuing.'));
}

function tiktok_ad_spend_fields(): array
{
    $spend=rec_parse_field([
        'label'=>tx('实际消耗金额（USD）','Actual spend (USD)'),'type'=>'money','required'=>false,
    ],$_POST['amount_cents']??'');
    $reported=$_POST['reported_return']??'';
    if (!is_string($reported)) throw tiktok_ad_spend_stale();
    $reported=trim($reported);
    if ($reported!=='' && !preg_match('/^\d{1,7}(?:\.\d{1,4})?$/D',$reported)) {
        throw new DomainException(tx('请输入 ADS 报表中的 ROI 或 ROAS 数字，最多四位小数。','Enter the ROI or ROAS from ADS with up to four decimal places.'));
    }
    $ratio=$reported===''?null:(float)$reported;
    $source=rec_parse_field([
        'label'=>tx('ADS 回报指标','ADS return metric'),'type'=>'enum','required'=>$ratio!==null,
        'choices'=>['shop_ads'=>true,'gmv_max'=>true],
    ],$_POST['reported_return_type']??'');
    $video=rec_parse_field([
        'label'=>tx('最佳视频链接','Top video link'),'type'=>'text','required'=>false,'max_length'=>2048,
    ],$_POST['best_video_url']??'');
    if ($video!=='') {
        $parts=parse_url($video);
        if (!filter_var($video,FILTER_VALIDATE_URL) || !in_array(strtolower($parts['scheme']??''),['http','https'],true)
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new DomainException(tx('请输入有效的视频链接（http 或 https）。','Enter a valid video link using HTTP or HTTPS.'));
        }
    }
    return [$spend,$ratio,$ratio!==null?$source:null,$video!==''?$video:null];
}

function tiktok_ad_spend_post(): void
{
    [$scope,,$issue]=tiktok_ad_spend_context();
    if ($issue!==null) throw new DomainException($issue);
    $week=tiktok_ad_spend_selected_week()->format('Y-m-d');
    $action=$_POST['record_action']??'';
    if (in_array($action,['publication-save','publication-delete'],true)) {
        if (($_POST['week_start']??null)!==$week) throw tiktok_ad_spend_stale();
        tiktok_video_totals_init();
        $db=db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            tiktok_video_publication_save($scope['account'],$week);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
        header('Location: '.rec_url('ad-spend',$scope+['date'=>$week,'saved'=>'publication']),true,303);
        exit;
    }
    if ($action==='video-totals') {
        if (($_POST['week_start']??null)!==$week || !is_string($_POST['video_ver']??null) || !ctype_digit($_POST['video_ver'])) throw tiktok_ad_spend_stale();
        $counts=[];
        foreach (['recovered_videos','owned_videos_published'] as $field) {
            $value=rec_parse_field(['label'=>tx('视频数量','Video count'),'type'=>'count','required'=>false],$_POST[$field]??'');
            $counts[]=$value===''?null:$value;
        }
        tiktok_video_totals_init();
        $db=db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            tiktok_video_totals_save($scope['account'],$week,(int)$_POST['video_ver'],...$counts);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
        header('Location: '.rec_url('ad-spend',$scope+['date'=>$week,'saved'=>'videos']),true,303);
        exit;
    }
    $version=$_POST['ver']??null;
    if (($_POST['week_start']??null)!==$week || !is_string($version) || !ctype_digit($version)
        || !in_array($action,['save','delete'],true)) throw tiktok_ad_spend_stale();
    $values=$action==='save' ? tiktok_ad_spend_fields() : [];

    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        [,,$issue]=tiktok_ad_spend_context();
        if ($issue!==null) throw new DomainException($issue);
        $account=$scope['account'];
        $current=tiktok_ad_spend_find($account,$week);
        if ((string)($current['ver']??0)!==$version || ($action==='delete' && !$current)) throw tiktok_ad_spend_stale();
        if ($action==='delete') {
            $db->prepare('DELETE FROM op_tiktok_weekly_ad_spend WHERE account_id=? AND week_start=?')
                ->execute([$account,$week]);
        } else {
            [$spend,$ratio,$source,$video]=$values;
            $legacySales=$current['attributed_sales_cents']??null;
            $legacySource=$current['attribution_type']??null;
            if ($spend===null && $ratio===null && $video===null && $legacySales===null) {
                throw new DomainException(tx('请至少填写一项广告数据或一个视频链接。','Enter an ad amount, a return metric, or a video link.'));
            }
            $db->prepare('INSERT INTO op_tiktok_weekly_ad_spend
                (account_id,week_start,amount_cents,reported_return,reported_return_type,best_video_url,
                    attributed_sales_cents,attribution_type,ver) VALUES(?,?,?,?,?,?,?,?,?)
                ON CONFLICT(account_id,week_start) DO UPDATE SET amount_cents=excluded.amount_cents,
                reported_return=excluded.reported_return,reported_return_type=excluded.reported_return_type,
                best_video_url=excluded.best_video_url,ver=excluded.ver')
                ->execute([$account,$week,$spend,$ratio,$source,$video,$legacySales,$legacySource,random_int(1,PHP_INT_MAX)]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    header('Location: '.rec_url('ad-spend',$scope+['date'=>$week,'saved'=>$action==='delete'?'delete':'1']),true,303);
    exit;
}

require_once __DIR__.'/tiktok-ad-spend-views.php';
