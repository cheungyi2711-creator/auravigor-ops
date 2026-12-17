<?php
declare(strict_types=1);

function lang_en(): bool { return ($_SESSION['locale'] ?? $_COOKIE['aura_language'] ?? 'zh') === 'en'; }
function tx(string $zh, string $en): string { return lang_en() ? $en : $zh; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }

function ui_pages(): array
{
    return [
        'home'=>[tx('项目总览','Overview'),'grid'],
        'progress'=>[tx('进度日志','Progress journal'),'journal'],
        'plans'=>[tx('周计划与月计划','Weekly & monthly plans'),'checklist'],
        'reports'=>[tx('周报与月报','Weekly and monthly reports'),'journal'],
        'tiktok-daily'=>[tx('每日记录表','Daily record'),'checklist'],
        'channels'=>[tx('业务板块','Business channels'),'layers'],
        'channel'=>[tx('业务板块','Business channel'),'layers'],
        'accounts'=>[tx('店铺与社媒账号','Stores & social accounts'),'store'],
        'social-posts'=>[tx('每日发帖','Daily posts'),'social'],
        'sales'=>[tx('销售记录','Sales records'),'chart'],
        'products'=>[tx('商品目录','Product catalog'),'box'],
        'orders'=>[tx('刷单记录','Commission orders'),'receipt'],
        'ads'=>[tx('广告充值','Ad top-ups'),'wallet'],
        'ad-spend'=>[tx('广告与视频周结','Weekly ads and video'),'wallet'],
        'warehouses'=>[tx('海外仓','Warehouses'),'warehouse'],
        'shipments'=>[tx('在途订单','In-transit shipments'),'box'],
        'inventory'=>[tx('库存与在途','Inventory & shipments'),'box'],
        'packaging'=>[tx('商品包装与头程成本','Product packaging and inbound freight'),'box'],
        'creators'=>[tx('达人私域库','Creator directory'),'people'],
        'outreach'=>[tx('每日达人数据','Daily creator activity'),'video'],
        'creator-videos'=>[tx('达人视频库','Creator video library'),'film'],
        'reference-videos'=>[tx('参考视频库','Reference video library'),'video'],
        'materials'=>[tx('素材库','Media library'),'layers'],
        'owned-assets'=>[tx('自营素材库','In-house assets'),'box'],
        'ai-assets'=>[tx('AI 素材库','AI assets'),'layers'],
        'scripts'=>[tx('脚本库','Script library'),'journal'],
        'script-files'=>[tx('脚本文件','Script files'),'journal'],
        'briefs'=>[tx('Brief 库','Brief library'),'receipt'],
        'social-images'=>[tx('社媒图片库','Social image library'),'social'],
        'product-white-images'=>[tx('产品白底图','White-background product images'),'box'],
        'tiktok-product-images'=>[tx('TikTok 商品主图素材库','TikTok product listing images'),'tiktok'],
        'sticker-images'=>[tx('贴图库','Sticker library'),'sticker'],
        'editors'=>[tx('剪辑外包','Freelance editors'),'film'],
        'reimbursements'=>[tx('报销表','Reimbursements'),'receipt'],
        'vault'=>[tx('密码库','Password vault'),'lock'],
    ];
}

function icon(string $name, int $size=20): string
{
    static $paths=[
        'grid'=>'<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'journal'=>'<path d="M5 3h13a2 2 0 0 1 2 2v16H6a3 3 0 0 1-3-3V5a2 2 0 0 1 2-2Zm-2 14c0-1.3 1-2 3-2h14M8 7h8m-8 4h5"/>',
        'checklist'=>'<rect x="4" y="4" width="16" height="17" rx="2"/><path d="M9 4V2h6v2M7.5 11l1.5 1.5 3-4m1.5 2h3m-9 6h9"/>',
        'layers'=>'<path d="m12 3 10 5-10 5L2 8l10-5Zm-9 9 9 5 9-5m-18 4 9 5 9-5"/>',
        'sticker'=>'<path d="M14 21H7a4 4 0 0 1-4-4V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4v7l-7 7Zm0 0v-4a3 3 0 0 1 3-3h4M8 9h.1m6 0h.1M8 13a4 4 0 0 0 5 1"/>',
        'store'=>'<path d="M4 10v10h16V10M3 10l2-6h14l2 6M3 10c0 4 5 4 5 0 0 4 7 4 7 0 0 4 6 4 6 0M8 20v-5h5v5"/>',
        'chart'=>'<path d="M3 4v16h18M7 15v-4m5 4V8m5 7V5"/>',
        'box'=>'<path d="m12 2 9 5v10l-9 5-9-5V7l9-5ZM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5v4"/>',
        'receipt'=>'<path d="M6 3l2 1 2-1 2 1 2-1 2 1 2-1v18l-2-1-2 1-2-1-2 1-2-1-2 1V3Zm3 5h6m-6 4h6m-6 4h3"/>',
        'wallet'=>'<path d="M3 8V6c0-1.2 1-2 2-2h12v3M3 8c0-1 1-1 2-1h15v13H5a2 2 0 0 1-2-2V8Z"/><path d="M20 11h-5v5h5m-3-2.5h.1"/>',
        'warehouse'=>'<path d="M2 9 12 3l10 6M4 9v12h16V9M8 21V11h8v10M8 14h8m-8 3h8"/>',
        'people'=>'<circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6m1 3a5 5 0 0 1 4 5"/>',
        'film'=>'<rect x="3" y="7" width="18" height="14" rx="2"/><path d="m3 7 17-4 1 4M7 6l2 2m4-4 3 3m-6 5 5 3-5 3v-6Z"/>',
        'video'=>'<rect x="3" y="5" width="13" height="14" rx="2"/><path d="m16 10 5-3v10l-5-3"/>',
        'lock'=>'<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/>',
        'out'=>'<path d="M10 4H5v16h5m-1-8h12m-5-5 5 5-5 5"/>',
        'calendar'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v5m10-5v5M3 11h18m-14 4h2m3 0h2"/>',
        'arrow'=>'<path d="M4 12h15m-6-6 6 6-6 6"/>',
        'chev'=>'<path d="m9 5 7 7-7 7"/>',
        'back'=>'<path d="M20 12H4m6-6-6 6 6 6"/>',
        'plus'=>'<path d="M12 5v14M5 12h14"/>',
        'menu'=>'<path d="M3 6h18M3 12h18M3 18h18"/>',
        'shield'=>'<path d="m12 2 8 3v6c0 5-3.5 8.5-8 11-4.5-2.5-8-6-8-11V5l8-3Z"/><path d="m8.5 12 2.5 2.5 4.5-5"/>',
        'globe'=>'<circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3 12h18"/>',
        'social'=>'<path d="M20 10a7 7 0 0 1-7 7H8l-5 3v-5a7 7 0 0 1-1-4c0-4 4-7 9-7s9 2 9 6Z"/><path d="M12 20h4l5 2v-4a6 6 0 0 0 1-4"/>',
        'tiktok'=>'<path fill="currentColor" stroke="none" d="M14 2h3c.4 2.4 1.8 4 4.2 4.4v3.2a9.3 9.3 0 0 1-4.3-1.4v7.1a6.6 6.6 0 1 1-6.5-6.6v3.4a3.2 3.2 0 1 0 3.5 3.2V2Z"/>',
        'amazon'=>'<path fill="currentColor" stroke="none" d="M14.7 13.8c-1.4 1.4-2.5 1.8-4.2 1.8-2.4 0-3.9-1.3-3.9-3.5 0-2.8 2.4-4.3 7.3-4.4v-.5c0-1.2-.6-1.8-1.8-1.8-1 0-1.8.6-2.1 1.4l-2.9-.5C7.7 3.9 9.5 3 12.4 3c3.4 0 4.9 1.5 4.9 4.4v4.5c0 1 .3 1.4 1 2.3l-2.2 1.7-1.4-2.1Zm-.8-4.2c-2.5 0-4 .7-4 2.2 0 .9.6 1.5 1.3 1.5 1.6 0 2.7-1.4 2.7-3.7Z"/><path d="M3 17c5 4.5 12 5 17 .5m-3.7.1 4.2-.9-.7 3.8"/>',
        'check'=>'<path d="m4 12 5 5L20 6"/>',
        'flag'=>'<path d="M4 22V4m0 1c5-4 9 4 16-1v10c-7 4-11-4-16 0"/>',
        'eye'=>'<path d="M2 12S6 5 12 5s10 7 10 7-4 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
        'user'=>'<circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/>',
        'plane'=>'<path d="m3 12 7 1 6-8c2-2 4-2 4-1 1 1 0 3-1 5l-5 7 1 5-2 1-3-6-6-2-1-2Z"/>',
        'pin'=>'<path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 1 1 14 0Z"/><circle cx="12" cy="10" r="2"/>',
        'clock'=>'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    ];
    return '<svg class="ic" aria-hidden="true" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">'.($paths[$name] ?? $paths['grid']).'</svg>';
}

function logo(bool $workspace = false): string
{
    $src = $workspace ? '?p=workspace-photo' : 'login-logo.webp';
    $mark = '<span class="brand-mark brand-mark-photo" aria-hidden="true"><img src="'.$src.'" alt="" width="41" height="41"></span>';
    return $mark.'<span class="brand-type">AuraVigor<span>'.tx('运营工作台','Operations desk').'</span></span>';
}

function language_picker(): void
{
    $query = $_GET;
    unset($query['lang']);
    echo '<nav class="languages" aria-label="'.tx('界面语言','Interface language').'">'.icon('globe',15);
    foreach (['zh'=>'中文','en'=>'EN'] as $code=>$label) {
        $active = ($code==='en')===lang_en();
        echo '<a href="?'.h(http_build_query(array_merge($query,['lang'=>$code]))).'" lang="'.$code.'"'.($active?' aria-current="true"':'').'>'.$label.'</a>';
    }
    echo '</nav>';
}

function html_start(string $title, bool $showBanner = false): void
{
    echo '<!doctype html><html lang="'.(lang_en()?'en':'zh-CN').'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="color-scheme" content="light"><title>'.h($title).' · AuraVigor</title><link rel="icon" href="brand.svg" type="image/svg+xml"><link rel="stylesheet" href="style.css?v=16">';
    if ($showBanner) echo '<link rel="stylesheet" href="banner.css?v=2">';
    echo '<script defer src="app.js?v=12"></script></head><body>';
}

function friendly_day(): string
{
    $week=['星期日','星期一','星期二','星期三','星期四','星期五','星期六'];
    return lang_en()? date('l, M j, Y') : date('Y年n月j日').' · '.$week[(int)date('w')];
}
