<?php
declare(strict_types=1);

function render_login(string $error): void
{
    html_start(tx('登录','Sign in')); ?>
    <header class="login-bar"><div class="brand"><?=logo()?></div><?php language_picker(); ?></header>
    <main class="login-main">
      <div class="login-card">
        <div class="login-cover">
          <div class="cover-copy">
            <p class="eyeline"><i></i><?=tx('项目进度工作台','Project workspace')?></p>
            <h1><?=tx('小翼带着<span lang="en">AuraVigor</span><br>杀进美国了','Xiaoyi takes<br>AuraVigor to America')?></h1>
            <div class="cover-channels">TikTok<span>/</span><?=tx('亚马逊','Amazon')?><span>/</span><?=tx('独立站','Web store')?><span>/</span><?=tx('社媒','Social media')?></div>
          </div>
          <div class="cover-art"></div>
        </div>
        <div class="login-form-area">
          <div class="sign-icon"><?=icon('lock',23)?></div>
          <h2><?=tx('登录工作台','Sign in')?></h2>
          <?php if ($error!==''): ?><p class="alert" role="alert"><?=h($error)?></p><?php endif; ?>
          <form method="post" action="?p=login" class="login-form">
            <?=csrf_field()?><input type="hidden" name="action" value="login">
            <label><?=tx('账号','Username')?><span class="input-shell"><?=icon('user',17)?><input type="text" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" required maxlength="128" placeholder="<?=tx('输入账号','Enter your username')?>" value="<?=h(is_string($_POST['username']??null)?$_POST['username']:'')?>"></span></label>
            <label><?=tx('密码','Password')?><span class="input-shell"><?=icon('lock',17)?><input id="login-password" type="password" name="password" autocomplete="current-password" required maxlength="1024" placeholder="<?=tx('输入登录密码','Enter your password')?>"><button type="button" class="eye" data-toggle-password aria-label="<?=tx('显示密码','Show password')?>" aria-pressed="false"><?=icon('eye',17)?></button></span></label>
            <button class="btn btn-primary login-submit" type="submit"><?=tx('登录','Sign in')?><?=icon('arrow',18)?></button>
          </form>
        </div>
      </div>
    </main></body></html><?php
}

function shell_start(string $page,string $error): void
{
    $pages=ui_pages(); $title=$pages[$page][0];
    $context=workspace_context();
    if ($page==='channel' && $context && !$context['invalid_account']) {
        $title=$context['account']['name']??workspace_channel_name($context['channel']);
    }
    if ($page==='sales' && ($context['channel']['code']??null)==='amazon') $title=tx('销售额','Sales revenue');
    if ($page==='plans' && in_array($_GET['period']??null,['week','month'],true)) {
        $title=$_GET['period']==='week'?tx('周计划','Weekly plans'):tx('月计划','Monthly plans');
    }
    $active=match ($page) {
        'inventory','shipments'=>'warehouses',
        'accounts','channels'=>'progress',
        default=>$page,
    };
    if ($page==='scripts' || workspace_media_page($page)) $active='materials';
    $scopeId=$active!=='progress'?(int)($context['channel']['id']??0):0;
    html_start($title,$page==='home'); ?>
    <a class="skip-link" href="#main-content"><?=tx('跳至内容','Skip to content')?></a>
    <div class="layout">
      <aside class="sidebar" id="sidebar">
        <a class="brand side-brand" href="?p=home"><?=logo(true)?></a>
        <nav class="side-links" aria-label="<?=tx('主导航','Main navigation')?>">
          <p class="side-label"><?=tx('工作空间','Workspace')?></p>
          <?php foreach(['home'=>'home','progress'=>'accounts'] as $id=>$target): ?><a class="side-link <?=$active===$id?'active':''?>" <?=$active===$id?'aria-current="page"':''?> href="?p=<?=$target?>"><?=icon($pages[$id][1],18)?><span><?=h($pages[$id][0])?></span></a><?php endforeach; ?>
          <p class="side-label"><?=tx('业务板块','Business channels')?></p>
          <?php foreach(workspace_channels() as $channel):
              $id=(int)$channel['id']; $selected=$scopeId===$id; ?>
              <a class="side-link <?=$selected?'active':''?>" <?=$selected?'aria-current="page"':''?> href="?p=channel&amp;channel=<?=$id?>"><?=icon(workspace_icon($channel['code']),18)?><span><?=h(workspace_channel_name($channel))?></span></a>
          <?php endforeach; ?>
          <p class="side-label"><?=tx('运营支持','Operations support')?></p>
          <?php foreach(['editors','warehouses','materials'] as $id): ?><a class="side-link <?=$active===$id?'active':''?>" <?=$active===$id?'aria-current="page"':''?> href="?p=<?=$id?>"><?=icon($pages[$id][1],18)?><span><?=h($pages[$id][0])?></span></a><?php endforeach; ?>
        </nav>
        <div class="side-foot">
          <a class="vault-link <?=$page==='vault'?'active':''?>" <?=$page==='vault'?'aria-current="page"':''?> href="?p=vault"><span class="vault-mini"><?=icon('lock',17)?></span><?=tx('密码库','Password vault')?><?=icon('chev',13)?></a>
          <form method="post" action="?p=logout"><?=csrf_field()?><button class="exit-btn" type="submit"><?=icon('out',16)?><?=tx('退出登录','Sign out')?></button></form>
        </div>
      </aside>
      <button type="button" class="shade" data-nav-close tabindex="-1" aria-label="<?=tx('关闭菜单','Close menu')?>"></button>
      <div class="main-column">
        <header class="topbar">
          <button type="button" class="mobile-nav" data-nav-toggle aria-expanded="false" aria-controls="sidebar" aria-label="<?=tx('打开导航','Open navigation')?>"><?=icon('menu')?></button>
          <?php if($page!=='home'): ?><div class="crumb"><?=icon('layers',16)?><a href="?p=home"><?=h(site_title())?></a></div><?php endif; ?>
          <div class="bar-right"><?php language_picker(); ?><span class="avatar" title="<?=h(auth_username())?>"><?=icon('user',17)?></span></div>
        </header>
        <main id="main-content" class="content <?=$page==='home'?'dashboard':'inner-page'?>"<?=$page==='home'?' aria-label="'.h($title).'"':''?>>
        <?php if($error!==''): ?><div class="alert" role="alert"><?=h($error)?></div><?php endif; ?>
        <?php if($page!=='home'): ?>
        <a class="btn btn-secondary page-back" href="<?=h(workspace_back_url($page,$context))?>"><?=icon('back',15)?><?=tx('返回上一页','Back')?></a>
        <div class="page-heading"><h1><?=h($title)?></h1><span class="date-line"><?=icon('calendar',15)?><?=h(friendly_day())?></span></div>
        <?php workspace_parent_links($context); ?>
        <?php
        endif;
}

function dashboard(): void
{
    require_once __DIR__.'/banner.php';
    $data=dashboard_data();
    ?>
    <?php golden_gate_banner(); ?>
    <section class="channel-section">
      <div class="section-title"><h2><?=tx('业务板块','Business channels')?></h2><a href="?p=channels"><?=tx('管理板块','Manage channels')?><?=icon('arrow',15)?></a></div>
      <div class="channel-grid">
      <?php foreach($data['channels'] as $ch):
        $id=(int)$ch['id']; $code=strtolower($ch['code']??'');
        $type=match($code){'tiktok'=>'tiktok','amazon'=>'amazon','website'=>'web','social'=>'social',default=>'other'};
        $ic=match($type){'web'=>'globe','other'=>'layers',default=>$type};
        $accountCount=(int)$ch['account_count'];
        $description=match($type){'tiktok'=>tx($accountCount.' 个关联店铺',$accountCount.' linked stores'),'social'=>tx($accountCount.' 个社媒账号',$accountCount.' social accounts'),default=>tx($accountCount.' 个关联账号',$accountCount.' linked accounts')};
        ?>
        <a class="channel-card channel-<?=$type?>" href="?p=channel&amp;channel=<?=$id?>"><span class="channel-icon"><?=icon($ic,23)?></span><span class="channel-info"><strong><?=h($ch['name'])?></strong><small><?=h($description)?></small></span><?=icon('chev',14)?></a>
      <?php endforeach; ?></div>
    </section>
    <section class="low-panel recent-panel"><div class="section-title"><h2><?=tx('近期动态','Recent activity')?></h2><a href="?p=accounts"><?=tx('进度日志','Journal')?><?=icon('arrow',14)?></a></div>
        <?php if(!$data['activity']): ?><div class="empty-state"><span class="empty-icon"><?=icon('journal',21)?></span><div><b><?=tx('还没有运营动态','No activity yet')?></b></div></div>
        <?php else: ?><ul class="activity-list"><?php foreach(array_slice($data['activity'],0,5) as $row): ?><li><span class="activity-dot"></span><div><a href="<?=h($row['query']??rec_url($row['page']))?>"><?=h($row['title'])?></a><small><?=h($row['detail'])?></small></div><time><?=h($row['day'])?></time></li><?php endforeach; ?></ul><?php endif; ?>
    </section><?php
}
