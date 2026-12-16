<?php
declare(strict_types=1);

ini_set('display_errors','0');
require_once dirname(__DIR__).'/app/core.php';
require_once dirname(__DIR__).'/app/ui.php';
require_once dirname(__DIR__).'/app/screens.php';

function go(string $query): never
{
    header('Location: ?'.$query,true,303);
    exit;
}

try {
    // The PHP preview server falls back to index.php when an asset does not exist.
    if (PHP_SAPI==='cli-server' && !in_array(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH), ['/','/index.php'],true)) {
        http_response_code(404);
        exit;
    }
    boot();
    if ($_SERVER['REQUEST_METHOD']==='GET' && in_array($_GET['lang']??'', ['zh','en'],true)) {
        $locale=$_GET['lang'];
        $_SESSION['locale']=$locale;
        setcookie('aura_language',$locale,['expires'=>time()+31536000,'path'=>'/','secure'=>session_get_cookie_params()['secure'],'httponly'=>true,'samesite'=>'Lax']);
        $query=$_GET;
        unset($query['lang']);
        go(http_build_query($query ?: ['p'=>'home']));
    }
    $page=is_string($_GET['p']??null)?$_GET['p']:'home';
    $post=$_SERVER['REQUEST_METHOD']==='POST';
    if (!$post && $_SERVER['REQUEST_METHOD']!=='GET' && $_SERVER['REQUEST_METHOD']!=='HEAD') {
        header('Allow: GET, HEAD, POST');
        http_response_code(405);
        exit;
    }
    $workspaceImage=match ($page) {
        'banner'=>'golden-gate-together.webp',
        'workspace-photo'=>'workspace-photo.webp',
        default=>null,
    };
    if ($workspaceImage!==null && !$post) {
        if (!logged_in()) {
            http_response_code(404);
            exit;
        }
        $path=dirname(__DIR__).'/app/'.$workspaceImage;
        if (!is_file($path)) {
            http_response_code(404);
            exit;
        }
        session_write_close();
        header('Content-Type: image/webp');
        header('Content-Length: '.filesize($path));
        if ($_SERVER['REQUEST_METHOD']==='GET') readfile($path);
        exit;
    }
    $error='';
    if ($post) {
        try { csrf_check(is_string($_POST['csrf']??null)?$_POST['csrf']:null); }
        catch (RuntimeException $e) { http_response_code(403); $error=$e->getMessage(); }
    }
    if (!logged_in()) {
        if ($post && $error==='') {
            if ($page==='login') {
                $username=is_string($_POST['username']??null)?$_POST['username']:'';
                $password=is_string($_POST['password']??null)?$_POST['password']:'';
                if (login($username,$password)) go('p=home');
                $error=tx('登录失败，请核对账号和密码。连续多次失败后，请稍后重试。','Sign-in failed. Check your username and password. After repeated attempts, try again later.');
                http_response_code(401);
            } else {
                $error=tx('会话已结束，请重新登录。','Your session has ended. Please sign in again.');
                http_response_code(401);
            }
        }
        render_login($error);
        exit;
    }
    if ($page==='logout') {
        if ($post && $error==='') { logout(); go('p=login'); }
        $page='home';
    }
    if ($page==='login') go('p=home');
    if (!$post && $page==='materials' && ($_GET['view']??'')==='creator') go('p=creator-videos');
    if (!array_key_exists($page,ui_pages())) {
        http_response_code(404);
        $error=tx('找不到这个页面。','That page could not be found.');
        $page='home';
    }
    require_once dirname(__DIR__).'/app/modules.php';
    require_once dirname(__DIR__).'/app/workspace.php';
    if ($page==='progress') {
        if (!$post) {
            $channel=rec_unsigned($_GET['channel']??'');
            go(http_build_query(['p'=>'accounts']+($channel ? ['channel'=>$channel] : [])));
        }
        if ($error==='') {
            header('Allow: GET, HEAD');
            http_response_code(405);
        }
        exit;
    }
    $mediaPage=workspace_media_page($page);
    if ($mediaPage || $page==='scripts') {
        if (isset($_GET['channel']) || isset($_GET['account']) || isset($_GET['source']) || isset($_GET['creator'])) {
            unset($_GET['channel'],$_GET['account'],$_GET['source'],$_GET['creator']);
            if (!$post) go(http_build_query($_GET));
        }
        require_once dirname(__DIR__).'/app/creator-videos.php';
        if ($mediaPage && !$post && isset($_GET['file'])) media_library_file($page);
    }
    $extra=match ($page) {
        'vault'=>'vault.php',
        'editors'=>'editors.php',
        'social-posts'=>'social-posts.php',
        'warehouses','inventory','shipments'=>'warehouse.php',
        'packaging'=>'packaging.php',
        'creators','outreach'=>'creator-work.php',
        'scripts'=>'scripts.php',
        'reports'=>'reports.php',
        'tiktok-daily'=>'tiktok-daily.php',
        'ad-spend'=>'tiktok-ad-spend.php',
        'reimbursements'=>'reimbursements.php',
        default=>null,
    };
    if ($extra!==null) require_once dirname(__DIR__).'/app/'.$extra;
    if ($page==='reports' && !$post && isset($_GET['format'])) {
        try { reports_download(); }
        catch (DomainException $e) { http_response_code(422); $error=$e->getMessage(); }
    }
    if ($post && $error==='' && $page!=='home') {
        try {
            match ($page) {
                'vault'=>vault_post(),
                'editors'=>editors_post(),
                'social-posts'=>social_posts_post(),
                'shipments'=>shipments_post(),
                'packaging'=>packaging_post(),
                'creators'=>creator_directory_post(),
                'outreach'=>creator_outreach_post(),
                'scripts'=>scripts_post(),
                'tiktok-daily'=>tiktok_daily_post(),
                'ad-spend'=>tiktok_ad_spend_post(),
                'reimbursements'=>reimbursement_post(),
                'channel','materials','reports'=>null,
                default=>$mediaPage ? media_library_post($page) : records_post($page),
            };
        } catch (DomainException $e) {
            http_response_code(422);
            $error=$e->getMessage();
        }
    }
    ob_start();
    shell_start($page,$error);
    match ($page) {
        'home'=>dashboard(),
        'channel'=>workspace_channel_page(),
        'vault'=>vault_page(),
        'editors'=>editors_page(),
        'social-posts'=>social_posts_page(),
        'warehouses'=>warehouse_hub_page(),
        'inventory'=>warehouse_inventory_page(),
        'shipments'=>shipments_page(),
        'packaging'=>packaging_page(),
        'creators'=>creator_directory_page(),
        'outreach'=>creator_outreach_page(),
        'materials'=>workspace_materials_page(),
        'scripts'=>scripts_page(),
        'reports'=>reports_page(),
        'tiktok-daily'=>tiktok_daily_page(),
        'ad-spend'=>tiktok_ad_spend_page(),
        'reimbursements'=>reimbursement_page(),
        default=>$mediaPage ? media_library_page($page) : records_page($page),
    };
    echo '</main></div></div></body></html>';
    ob_end_flush();
} catch (Throwable $e) {
    if (ob_get_level()>0) ob_end_clean();
    http_response_code(500);
    error_log('AuraVigor: '.get_class($e).' in '.basename($e->getFile()).' line '.$e->getLine());
    html_start(tx('暂时无法打开工作台','Workspace unavailable'));
    echo '<main class="error-screen"><h1>'.tx('暂时无法打开工作台','Workspace temporarily unavailable').'</h1><p>'.tx('请稍后重试。','Please try again shortly.').'</p><a href="?p=home">'.tx('返回工作台','Return to workspace').'</a></main></body></html>';
}
