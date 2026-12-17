<?php
declare(strict_types=1);

function workspace_channels(): array
{
    static $channels;
    records_init();
    return $channels ??= rec_all('SELECT id,name,code FROM op_channels ORDER BY id');
}

function workspace_context(): array
{
    static $context;
    if (isset($context)) return $context;
    $id = rec_unsigned($_GET['channel'] ?? '');
    if (!$id) return $context = [];
    records_init();
    $channel = rec_one('SELECT id,name,code FROM op_channels WHERE id=?', [$id]);
    if (!$channel) return $context = [];
    $aid = rec_unsigned($_GET['account'] ?? '');
    $account = $aid ? rec_one('SELECT * FROM op_accounts WHERE id=? AND channel_id=?', [$aid,$id]) : [];
    return $context = ['channel'=>$channel, 'account'=>$account, 'invalid_account'=>$aid && !$account];
}

function workspace_icon(?string $code): string
{
    return match ($code) {
        'tiktok', 'amazon', 'social' => $code,
        'website' => 'globe',
        default => 'layers',
    };
}

function workspace_channel_name(array $channel): string
{
    return rec_channel_name($channel['name'], $channel['code']);
}

function workspace_media_page(string $page): bool
{
    return in_array($page,['creator-videos','reference-videos','owned-assets','ai-assets','briefs','script-files','social-images','product-white-images','tiktok-product-images','sticker-images'],true);
}

function workspace_back_url(string $page, array $context): string
{
    if ($page==='packaging' && isset($_GET['product'])) {
        $product=$_GET['product'];
        $editing=($_GET['mode']??'')==='edit';
        return rec_url('packaging',$editing && is_string($product) ? ['product'=>$product] : []);
    }
    if ($page==='script-files') {
        $product=rec_unsigned($_GET['product']??'');
        return rec_url('scripts',$product ? ['product'=>$product] : []);
    }
    $detail = workspace_media_page($page) ? isset($_GET['view']) || ($_GET['mode']??'')==='new' : match ($page) {
        'vault' => isset($_GET['add']) || isset($_GET['view']) || isset($_GET['edit']) || isset($_GET['remove']) || isset($_GET['import']),
        'editors' => isset($_GET['activity']) || isset($_GET['payment']) || isset($_GET['details'])
            || isset($_GET['edit']) || isset($_GET['remove']) || ($_GET['mode'] ?? '') === 'new',
        'shipments' => isset($_GET['view']) || isset($_GET['edit']) || isset($_GET['arrive']) || ($_GET['mode'] ?? '') === 'new',
        'outreach' => isset($_GET['edit']) || isset($_GET['remove']) || in_array($_GET['mode']??null,['new','history'],true),
        'scripts' => isset($_GET['view']) || isset($_GET['edit']) || isset($_GET['remove']) || ($_GET['mode']??'')==='new',
        'channel', 'social-posts', 'tiktok-daily' => false,
        default => isset($_GET['edit']) || isset($_GET['remove']) || ($_GET['mode'] ?? '') === 'new',
    };
    if ($detail) {
        $filters = array_intersect_key($_GET, array_flip(['channel','account','warehouse','period','scope','pg','vp','day','date','month','status','currency','product','source','legacy']));
        return rec_url($page, array_filter($filters, 'is_string'));
    }
    $parent = match ($page) {
        'inventory', 'shipments', 'packaging' => 'warehouses',
        'accounts' => $context ? 'channel' : 'channels',
        'scripts' => 'materials',
        'products' => 'sales',
        default => $context ? 'channel' : (workspace_media_page($page) ? 'materials' : 'home'),
    };
    if (!$context) return rec_url($parent);
    $scope = ['channel'=>(int)$context['channel']['id']];
    if ($context['account'] && $page!=='channel') $scope['account']=(int)$context['account']['id'];
    if ($page==='channel' && !$context['account']) return rec_url('home');
    return rec_url($parent, $scope);
}

function workspace_parent_links(array $context): void
{
    if (!$context) return;
    $channel = $context['channel'];
    $account = $context['account'];
    $base = ['channel'=>(int)$channel['id']];
    ?>
    <nav class="workspace-path" aria-label="<?=tx('业务导航','Business navigation')?>">
      <a href="<?=h(rec_url('home'))?>"><?=tx('项目总览','Overview')?></a>
      <?=icon('chev',12)?><a href="<?=h(rec_url('channel',$base))?>"><?=h(workspace_channel_name($channel))?></a>
      <?php if ($account): ?>
        <?=icon('chev',12)?><a href="<?=h(rec_url('channel',$base+['account'=>(int)$account['id']]))?>"><?=h($account['name'])?></a>
      <?php endif; ?>
    </nav>
    <?php
}

function workspace_card(string $page, array $query, string $label, string $glyph, string $detail = ''): void
{
    ?>
    <a class="channel-card workspace-link" href="<?=h(rec_url($page,$query))?>">
      <span class="channel-icon"><?=icon($glyph,21)?></span>
      <span class="channel-info"><strong><?=h($label)?></strong><?php if ($detail!==''): ?><small><?=h($detail)?></small><?php endif; ?></span>
      <?=icon('chev',14)?>
    </a>
    <?php
}

function workspace_can_report(array $context): bool
{
    if (!$context || $context['invalid_account']) return false;
    $account = $context['account'];
    return match ($context['channel']['code']) {
        'tiktok', 'amazon', 'website' => !$account || $account['kind'] === 'shop',
        'social' => !$account || in_array($account['platform'], ['facebook', 'instagram'], true),
        default => false,
    };
}

function workspace_channel_accounts(array $channel): array
{
    return $channel['code'] === 'social'
        ? rec_all("SELECT id,name,platform subtype FROM op_accounts WHERE channel_id=? AND platform IN ('facebook','instagram') ORDER BY name", [$channel['id']])
        : rec_all("SELECT id,name,subtype FROM op_accounts WHERE channel_id=? AND kind='shop' ORDER BY id", [$channel['id']]);
}

function workspace_channel_page(): void
{
    $context = workspace_context();
    if (!$context || $context['invalid_account']) {
        http_response_code(404);
        echo '<div class="record-panel">'.h(tx('找不到这个板块或账号。','This business area or account could not be found.')).'</div>';
        return;
    }
    $channel = $context['channel'];
    $account = $context['account'];
    $code = $channel['code'];
    $base = ['channel'=>(int)$channel['id']];
    $scope = $base + ($account ? ['account'=>(int)$account['id']] : []);
    $isTiktokShop = $code==='tiktok' && $account && $account['kind']==='shop';
    if (workspace_can_report($context)) {
        echo '<div class="record-tools">';
        if ($isTiktokShop) echo rec_link('tiktok-daily',tx('每日记录表','Daily record'),$scope,'record-button');
        echo rec_link('reports',tx('下载周报 / 月报','Download weekly or monthly report'),$scope,'record-button secondary'),'</div>';
    }
    if (!$account && in_array($code,['tiktok','amazon','website','social'],true)) {
        $accounts = workspace_channel_accounts($channel);
        [$sectionTitle,$accountIcon]=match ($code) {
            'tiktok'=>[tx('TikTok 店铺','TikTok shops'),'store'],
            'amazon'=>[tx('亚马逊店铺','Amazon stores'),'store'],
            'website'=>[tx('选择网站','Choose a website'),'globe'],
            'social'=>[tx('社媒平台','Social platforms'),'social'],
        };
        ?>
        <section class="workspace-section">
          <div class="section-title">
            <h2><?=h($sectionTitle)?></h2>
            <?php if ($code==='amazon'): ?>
              <a href="<?=h(rec_url('accounts',$base+['mode'=>'new']))?>"><?=icon('plus',15)?><?=tx('新增店铺','Add store')?></a>
            <?php endif; ?>
          </div>
          <div class="workspace-grid">
            <?php foreach($accounts as $entry): ?>
              <?php workspace_card('channel',$base+['account'=>(int)$entry['id']],$entry['name'],$accountIcon,$code==='tiktok'?$entry['subtype']:''); ?>
            <?php endforeach; ?>
          </div>
          <?php if (!$accounts): ?><p class="record-empty"><?=tx('还没有关联账号。','No linked accounts yet.')?></p><?php endif; ?>
        </section>
        <?php
        if (in_array($code,['amazon','website'],true) && ($history=rec_channel_history_pages((int)$channel['id'],$code))) {
            $pages=ui_pages();
            echo '<section class="workspace-section"><div class="section-title"><h2>'.h(tx('未分配的旧记录','Unassigned historical records')).'</h2></div>';
            echo '<nav class="record-tabs" aria-label="'.h(tx('旧记录','Historical records')).'">';
            foreach ($history as $page) echo rec_link($page,$pages[$page][0],$base+['legacy'=>'1']);
            echo '</nav></section>';
        }
        if ($code!=='social') return;
    }

    if ($isTiktokShop) {
        workspace_tiktok_metrics((int)$account['id'],$scope);
    }

    if ($code==='social' && $account) {
        if (in_array($account['platform']??'', ['facebook','instagram'],true)) {
            echo '<section class="workspace-section"><div class="workspace-grid">';
            workspace_card('social-posts',$scope,tx('每日发帖','Daily posts'),'social');
            if ($account['platform']==='instagram') workspace_creator_cards($scope);
            echo '</div></section>';
        }
        return;
    }

    if (in_array($code,['tiktok','amazon','website'],true) && $account['kind']!=='shop') {
        http_response_code(404);
        echo '<div class="record-panel">'.h(tx('找不到这个店铺或网站。','This store or website could not be found.')).'</div>';
        return;
    }
    ?>
    <section class="workspace-section">
      <div class="section-title"><h2><?=tx('运营记录','Operations records')?></h2></div>
      <div class="workspace-grid">
        <?php if ($code!=='social') workspace_card('sales',$scope,$code==='amazon'?tx('销售额','Sales revenue'):tx('销售记录','Sales records'),'chart'); ?>
        <?php if ($code!=='website') workspace_card('ads',$scope,tx('广告充值','Ad top-ups'),'wallet'); ?>
        <?php if (!in_array($code,['website','social'],true)) workspace_card('orders',$scope,tx('刷单记录','Commission orders'),'receipt'); ?>
        <?php if ($isTiktokShop): ?>
          <?php workspace_card('tiktok-daily',$scope+['view'=>'comments'],tx('刷评论记录','Comment records'),'social'); ?>
          <?php workspace_creator_cards($scope); ?>
          <?php workspace_card('reimbursements',$scope+['status'=>'pending'],tx('待报销','Pending reimbursements'),'receipt'); ?>
        <?php endif; ?>
      </div>
    </section>
    <?php if ($code==='website') return; ?>
    <section class="workspace-section">
      <div class="section-title"><h2><?=tx('周月计划','Weekly and monthly plans')?></h2></div>
      <div class="workspace-grid">
        <?php workspace_card('plans',$scope+['period'=>'week','scope'=>'current'],tx('周计划','Weekly plans'),'checklist'); ?>
        <?php workspace_card('plans',$scope+['period'=>'month','scope'=>'current'],tx('月计划','Monthly plans'),'calendar'); ?>
      </div>
    </section>
    <?php
}

function workspace_creator_cards(array $scope): void
{
    workspace_card('creators',$scope,tx('达人私域库','Creator directory'),'people');
    workspace_card('outreach',$scope,tx('每日达人数据','Daily creator activity'),'video');
    workspace_card('creator-videos',[],tx('达人视频库','Creator video library'),'film');
}

function workspace_materials_page(): void
{
    echo '<section class="workspace-section"><div class="workspace-grid">';
    workspace_card('creator-videos',[],tx('达人视频库','Creator video library'),'film');
    workspace_card('reference-videos',[],tx('参考视频库','Reference video library'),'video');
    workspace_card('owned-assets',[],tx('自营素材库','In-house assets'),'box');
    workspace_card('ai-assets',[],tx('AI 素材库','AI assets'),'layers');
    workspace_card('scripts',[],tx('脚本库','Script library'),'journal');
    workspace_card('briefs',[],tx('Brief 库','Brief library'),'receipt');
    workspace_card('social-images',[],tx('社媒图片库','Social image library'),'social');
    workspace_card('product-white-images',[],tx('产品白底图','White-background product images'),'box');
    workspace_card('tiktok-product-images',[],tx('TikTok 商品主图素材库','TikTok product listing images'),'tiktok');
    workspace_card('sticker-images',[],tx('贴图库','Sticker library'),'sticker');
    echo '</div></section>';
}

function workspace_tiktok_metrics(int $accountId,array $scope): void
{
    $m = rec_tiktok_metrics($accountId);
    $cards = [
        ['sales','chart','blue',tx('本月销量','Units sold this month'),number_format($m['sales_units']),tx('件','units')],
        ['ads','wallet','green',tx('本月广告充值','Ad top-ups this month'),'$'.number_format($m['ad_cents']/100,2),'USD'],
        ['outreach','video','sky',tx('本月达人发布视频','Creator videos published this month'),number_format($m['videos']),tx('条','videos')],
        ['plans','checklist','mint',tx('待完成计划','Open plans'),number_format($m['open_plans']),tx('项','plans')],
    ];
    ?>
    <section class="metrics shop-metrics" aria-label="<?=tx('店铺指标','Shop metrics')?>">
      <?php foreach($cards as [$page,$glyph,$color,$label,$value,$unit]): ?>
        <a class="metric" href="<?=h(rec_url($page,$scope))?>">
          <div class="metric-label"><span class="metric-icon <?=$color?>"><?=icon($glyph,17)?></span><span><?=h($label)?></span></div>
          <div class="metric-value"><?=h($value)?><small><?=h($unit)?></small></div>
        </a>
      <?php endforeach; ?>
    </section>
    <?php
}
