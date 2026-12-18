<?php
declare(strict_types=1);

require_once __DIR__.'/media-delivery.php';
require_once __DIR__.'/media-chunks.php';

const MEDIA_UPLOAD_LIMIT=64*1024*1024;
const MEDIA_BATCH_LIMIT=20;

function media_files_init(): void
{
    records_init();
    $query="SELECT sql FROM sqlite_master WHERE type='table' AND name='op_media_files'";
    $schema=(string)rec_scalar($query);
    $current=static fn(string $sql): bool=>str_contains($sql,"'script-files'") &&
        !str_contains($sql,'library TEXT NOT NULL CHECK (library IN (');
    if ($current($schema)) return;
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $schema=(string)rec_scalar($query);
        if (!$current($schema)) {
            $table=$schema==='' ? 'op_media_files' : 'op_media_files_new';
            $db->exec(<<<SQL
CREATE TABLE $table (
    id INTEGER PRIMARY KEY,
    library TEXT NOT NULL CHECK (length(library)>0),
    account_id INTEGER REFERENCES op_accounts(id),
    creator_id INTEGER REFERENCES op_creators(id) ON DELETE SET NULL,
    reference_for INTEGER REFERENCES $table(id),
    product_id INTEGER REFERENCES op_products(id) ON DELETE SET NULL,
    disk_name TEXT NOT NULL UNIQUE,
    filename TEXT NOT NULL,
    content_type TEXT NOT NULL,
    bytes INTEGER NOT NULL CHECK (bytes>0),
    crc TEXT NOT NULL,
    uploaded_at INTEGER NOT NULL,
    CHECK (library='creator-videos' OR (account_id IS NULL AND creator_id IS NULL)),
    CHECK (creator_id IS NULL OR account_id IS NOT NULL),
    CHECK (library='reference-videos' OR reference_for IS NULL),
    CHECK (library IN ('owned-assets','ai-assets','briefs','script-files') OR product_id IS NULL)
);
SQL);
            if ($schema!=='') {
                $previousReference=str_contains($schema,'reference_for INTEGER') ? 'reference_for' : 'NULL';
                $previousProduct=str_contains($schema,'product_id INTEGER') ? 'product_id' : 'NULL';
                $db->exec(<<<SQL
INSERT INTO op_media_files_new(id,library,account_id,creator_id,reference_for,product_id,disk_name,filename,content_type,bytes,crc,uploaded_at)
    SELECT id,library,account_id,creator_id,$previousReference,$previousProduct,disk_name,filename,content_type,bytes,crc,uploaded_at FROM op_media_files;
DROP TABLE op_media_files;
ALTER TABLE op_media_files_new RENAME TO op_media_files;
SQL);
            }
            $db->exec(<<<'SQL'
CREATE INDEX op_media_by_library ON op_media_files(library,id DESC);
CREATE INDEX op_media_by_creator ON op_media_files(creator_id) WHERE creator_id IS NOT NULL;
CREATE INDEX op_media_by_reference ON op_media_files(reference_for,id DESC);
CREATE INDEX op_media_by_product ON op_media_files(product_id) WHERE product_id IS NOT NULL;
SQL);
            if ($db->query('PRAGMA foreign_key_check(op_media_files)')->fetch()) {
                throw new RuntimeException('Media references could not be migrated');
            }
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

// Material categories survive changes to a shop's catalog. Existing file IDs and
// their original links are preserved, but new files only use the material catalog.
function media_library_init(): void
{
    static $ready=false;
    if ($ready) return;
    media_files_init();
    $hasColumn="SELECT 1 FROM pragma_table_info('op_media_files') WHERE name='media_product_id'";
    $missing="SELECT 1 FROM op_products p WHERE trim(p.name)<>'' AND NOT EXISTS
        (SELECT 1 FROM op_media_products m WHERE m.name=trim(p.name)) LIMIT 1";
    if (rec_scalar($hasColumn) && !rec_scalar($missing)) {
        $ready=true;
        return;
    }
    $db=db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_media_products (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL COLLATE NOCASE UNIQUE CHECK (trim(name)<>'')
);
INSERT OR IGNORE INTO op_media_products(name)
    SELECT trim(name) FROM op_products WHERE trim(name)<>'' ORDER BY id;
SQL);
        if (!rec_scalar($hasColumn)) {
            $db->exec(<<<'SQL'
ALTER TABLE op_media_files ADD COLUMN media_product_id INTEGER REFERENCES op_media_products(id);
UPDATE op_media_files SET media_product_id=(
    SELECT m.id FROM op_products p JOIN op_media_products m ON m.name=trim(p.name)
    WHERE p.id=op_media_files.product_id
) WHERE product_id IS NOT NULL;
CREATE INDEX op_media_by_category ON op_media_files(library,media_product_id,id DESC);
SQL);
            if (rec_scalar('SELECT 1 FROM op_media_files WHERE product_id IS NOT NULL AND media_product_id IS NULL LIMIT 1')
                || $db->query('PRAGMA foreign_key_check(op_media_files)')->fetch()) {
                throw new RuntimeException('Media categories could not be migrated');
            }
        }
        $db->exec('COMMIT');
        $ready=true;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function media_product_exists(int $id): bool
{
    return $id>0 && rec_scalar('SELECT 1 FROM op_media_products WHERE id=?',[$id]);
}

function media_scope(): array
{
    $raw=$_GET['product']??'';
    if ($raw==='') return ['product'=>null,'query'=>[]];
    $product=rec_unsigned($raw);
    if (!media_product_exists($product)) {
        throw new DomainException(tx('找不到这个商品。','The product could not be found.'));
    }
    return ['product'=>$product,'query'=>['product'=>$product]];
}

function media_library_filter(string $page,array $scope): array
{
    if ($scope['product']!==null) return ['f.library=? AND f.media_product_id=?',[$page,$scope['product']]];
    return ['f.library=?',[$page]];
}

function media_product_options(): array
{
    return array_column(rec_all('SELECT id,name FROM op_media_products ORDER BY name'),'name','id');
}

function media_compact_actions(string $page): bool
{
    return in_array($page,['creator-videos','reference-videos'],true);
}

function media_batch_megabytes(string $page): int
{
    return media_supports_chunks($page) || in_array($page,['product-white-images','tiktok-product-images'],true) ? 512 : 256;
}

function media_folder(bool $create=false): string
{
    $folder=data_dir().'/videos';
    if ($create && !is_dir($folder) && !@mkdir($folder,0700) && !is_dir($folder)) {
        throw new DomainException(tx('目前无法保存文件。请稍后再试。','Files cannot be saved right now. Try again shortly.'));
    }
    if (is_link($folder)) throw new RuntimeException('Invalid media folder');
    return $folder;
}

function media_format(string $path,string $ext): ?array
{
    $ext=strtolower($ext);
    if (in_array($ext,['jpg','jpeg','png','webp'],true)) {
        $image=@getimagesize($path);
        return match ([$ext,$image[2]??null]) {
            ['jpg',IMAGETYPE_JPEG],['jpeg',IMAGETYPE_JPEG]=>['image/jpeg','jpg'],
            ['png',IMAGETYPE_PNG]=>['image/png','png'],
            ['webp',IMAGETYPE_WEBP]=>['image/webp','webp'],
            default=>null,
        };
    }
    $header=file_get_contents($path,false,null,0,4096);
    if ($header===false) return null;
    if ($ext==='zip') return media_zip_file($path,$header) ? ['application/zip','zip'] : null;
    if (in_array($ext,['pdf','docx','xlsx','pptx','txt'],true)) return media_brief_format($path,$ext,$header);
    if (strlen($header)<16) return null;
    if ($ext==='webm' && str_starts_with($header,"\x1a\x45\xdf\xa3") && str_contains($header,"\x42\x82\x84webm")) {
        return ['video/webm','webm'];
    }
    if (!in_array($ext,['mp4','mov'],true) || substr($header,4,4)!=='ftyp') return null;
    $boxSize=unpack('N',substr($header,0,4))[1];
    if ($boxSize<16 || $boxSize>strlen($header)) return null;
    $brand=substr($header,8,4);
    if ($ext==='mov' && $brand==='qt  ') return ['video/quicktime','mov'];
    if ($ext==='mp4' && preg_match('/^(?:iso[m2-9]|mp4[12]|avc1|hvc1|M4V |dash|MSNV)$/D',$brand)) return ['video/mp4','mp4'];
    return null;
}

function media_zip_file(string $path,string $header): bool
{
    if (!str_starts_with($header,"PK\x03\x04") && !str_starts_with($header,"PK\x05\x06")) return false;
    $offset=max(0,(int)filesize($path)-65557);
    $tail=file_get_contents($path,false,null,$offset);
    if ($tail===false || strlen($tail)<22) return false;
    // Read the end of the central directory without extracting or inflating any entry.
    for ($end=strlen($tail)-22;$end>=0;$end--) {
        if (substr_compare($tail,"PK\x05\x06",$end,4)!==0) continue;
        $parts=unpack('vdisk/vcentral/vlocal/vtotal/Vlength/Voffset/vcomment',substr($tail,$end+4,18));
        if ($parts['comment']!==strlen($tail)-$end-22) continue;
        return $parts['disk']===0 && $parts['central']===0 && $parts['local']===$parts['total'] &&
            $parts['offset']+$parts['length']<=$offset+$end;
    }
    return false;
}

function media_brief_format(string $path,string $ext,string $header): ?array
{
    if ($ext==='pdf') return preg_match('/^%PDF-[12]\.\d/D',$header) ? ['application/pdf','pdf'] : null;
    if ($ext==='txt') {
        $text=str_starts_with($header,"\xff\xfe") || str_starts_with($header,"\xfe\xff") ||
            !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$header);
        return $text ? ['text/plain','txt'] : null;
    }
    if (!str_starts_with($header,"PK\x03\x04")) return null;
    [$part,$subtype]=match($ext) {
        'docx'=>['word/document.xml','wordprocessingml.document'],
        'xlsx'=>['xl/workbook.xml','spreadsheetml.sheet'],
        'pptx'=>['ppt/presentation.xml','presentationml.presentation'],
    };
    try {
        $archive=new PharData($path,FilesystemIterator::SKIP_DOTS,null,Phar::ZIP);
        if (!isset($archive['[Content_Types].xml'],$archive[$part])) return null;
    } catch (Throwable) {
        return null;
    }
    return ['application/vnd.openxmlformats-officedocument.'.$subtype,$ext];
}

function media_previewable(string $type): bool
{
    return str_starts_with($type,'image/') || str_starts_with($type,'video/');
}

function media_safe_name(string $raw,string $ext): string
{
    $stem=pathinfo(basename(str_replace('\\','/',$raw)),PATHINFO_FILENAME);
    $stem=preg_replace('/[\x00-\x1f\x7f\\\\\/:*?"<>|]+/u','_',$stem)??'';
    preg_match('/^.{1,50}/us',trim($stem," .\t\r\n"),$prefix);
    $clean=rtrim($prefix[0]??'media',' .');
    if (preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])$/iD',$clean)) $clean='file-'.$clean;
    return $clean.'.'.$ext;
}

function media_uploaded_file(): array
{
    $file=$_FILES['media_file']??[];
    $error=$file['error']??UPLOAD_ERR_NO_FILE;
    if (in_array($error,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)) {
        throw new DomainException(tx('文件超过上传大小限制。','The file exceeds the upload size limit.'));
    }
    if ($error!==UPLOAD_ERR_OK || !is_string($file['name']??null) ||
        !is_string($file['tmp_name']??null) || !is_uploaded_file($file['tmp_name'])) {
        throw new DomainException(tx('请选择一个可上传的文件。','Choose a file to upload.'));
    }
    return $file;
}

function media_upload_product(array $scope): int
{
    $product=rec_unsigned($_POST['product_id']??'');
    if (!$product) throw new DomainException(tx('请选择商品。','Select a product.'));
    if ($scope['product']!==null && $product!==$scope['product']) {
        throw new DomainException(tx('请选择当前商品。','Select the current product.'));
    }
    return $product;
}

function media_upload(string $page,array $scope): never
{
    $file=media_uploaded_file();
    $path=$file['tmp_name'];
    $bytes=filesize($path);
    if ($bytes===false || $bytes===0 || $bytes>MEDIA_UPLOAD_LIMIT) {
        throw new DomainException(tx('文件须大于 0 且不超过 64 MB。','The file must be bigger than 0 and no larger than 64 MB.'));
    }
    $product=media_upload_product($scope);
    media_store_file($page,$product,$path,$file['name'],$bytes);
    $destination=$page==='script-files'
        ? rec_url('scripts',['product'=>$product,'saved_media'=>'1'])
        : rec_url($page,$scope['query']+['saved'=>'1']);
    header('Location: '.$destination,true,303);
    exit;
}

function media_store_file(string $page,int $product,string $path,string $name,int $bytes,bool $assembled=false): void
{
    $type=media_format($path,pathinfo($name,PATHINFO_EXTENSION));
    $accepted=$type!==null && match($page) {
        'creator-videos','reference-videos'=>str_starts_with($type[0],'video/') || $type[0]==='application/zip',
        'owned-assets','ai-assets'=>media_previewable($type[0]) || $type[0]==='application/zip',
        'social-images'=>str_starts_with($type[0],'image/'),
        'product-white-images','tiktok-product-images','sticker-images'=>str_starts_with($type[0],'image/') || $type[0]==='application/zip',
        'briefs','script-files'=>!str_starts_with($type[0],'video/'),
        default=>media_previewable($type[0]),
    };
    if (!$accepted) {
        throw new DomainException(tx('文件格式不受支持，或文件内容与后缀不一致。','The format is unsupported or the file does not match its extension.'));
    }
    $db=db();
    $crc=hash_file('crc32b',$path);
    if ($crc===false) throw new RuntimeException('Could not read uploaded media');
    $disk=bin2hex(random_bytes(20)).'.bin';
    $dest=media_folder(true).'/'.$disk;
    $db->exec('BEGIN IMMEDIATE');
    $moved=false;
    try {
        if (!media_product_exists($product)) {
            throw new DomainException(tx('请选择有效的商品。','Select an available product.'));
        }
        $moved=$assembled ? rename($path,$dest) : move_uploaded_file($path,$dest);
        if (!$moved) throw new DomainException(tx('上传文件未能保存。请稍后再试。','The upload could not be saved. Try again shortly.'));
        @chmod($dest,0600);
        $db->prepare('INSERT INTO op_media_files(library,media_product_id,disk_name,filename,content_type,bytes,crc,uploaded_at)
            VALUES (?,?,?,?,?,?,?,?)')->execute([
                $page,$product,$disk,media_safe_name($name,$type[1]),$type[0],$bytes,$crc,time(),
            ]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        if ($moved) @unlink($dest);
        throw $error;
    }
}

function media_find(string $page,array $scope,int $id): array
{
    [$filter,$params]=media_library_filter($page,$scope);
    return rec_one("SELECT f.*,p.name product_name FROM op_media_files f LEFT JOIN op_media_products p ON p.id=f.media_product_id
        WHERE $filter AND f.id=?", [...$params,$id]);
}

function media_library_post(string $page): never
{
    media_library_init();
    if (($_POST['video_action']??null)==='chunk') media_chunk_post($page);
    $scope=media_scope();
    switch ($_POST['video_action']??null) {
        case 'upload':
            media_upload($page,$scope);
        case 'single':
            media_download_one($page,$scope,$_POST['selected']??null);
        case 'batch':
            media_download_selected($page,$scope,$_POST['selected']??null);
        default:
            throw new DomainException(tx('无法识别这项操作。','This action is not available.'));
    }
}

function media_library_file(string $page): never
{
    if (!logged_in()) { http_response_code(404); exit; }
    media_library_init();
    try {
        $scope=media_scope();
    } catch (DomainException) {
        http_response_code(404);
        exit;
    }
    $row=media_find($page,$scope,rec_unsigned($_GET['file']??''));
    if (!$row || !($handle=media_file_handle($row))) {
        http_response_code(404);
        exit;
    }
    media_send_file($row,$handle,($_GET['download']??'')==='1' || !media_previewable($row['content_type']));
}

function media_library_page(string $page): void
{
    media_library_init();
    try {
        $scope=media_scope();
    } catch (DomainException $error) {
        if (http_response_code()<400) http_response_code(404);
        echo '<div class="record-empty">'.h($error->getMessage()).'</div>';
        return;
    }
    $query=$scope['query'];
    $view=rec_unsigned($_GET['view']??'');
    if ($view) {
        $row=media_find($page,$scope,$view);
        if (!$row) {
            http_response_code(404);
            echo '<div class="record-empty">'.h(tx('文件已不存在。','This file is no longer available.')).'</div>';
            return;
        }
        media_preview($page,$query,$row);
        return;
    }
    if (($_GET['saved']??'')==='1' || ($page==='script-files' && ($_GET['saved_media']??'')==='1')) {
        echo '<div class="record-notice" role="status">'.h(tx('文件已上传。','File uploaded.')).'</div>';
    }
    if (media_compact_actions($page)) {
        if (($_GET['mode']??null)==='new') {
            media_upload_form($page,$scope);
            return;
        }
    } else {
        media_upload_form($page,$scope);
    }
    media_list($page,$scope);
}

function media_upload_form(string $page,array $scope): void
{
    [$heading,$accept,$formats]=match($page) {
        'creator-videos','reference-videos'=>[tx('上传视频或 ZIP','Upload a video or ZIP'),'.mp4,.webm,.mov,.zip','MP4、WebM、MOV、ZIP'],
        'owned-assets','ai-assets'=>[tx('上传图片、视频或 ZIP','Upload an image, video or ZIP'),'.jpg,.jpeg,.png,.webp,.mp4,.webm,.mov,.zip','JPG、PNG、WebP、MP4、WebM、MOV、ZIP'],
        'social-images'=>[tx('上传图片','Upload image'),'.jpg,.jpeg,.png,.webp','JPG、PNG、WebP'],
        'tiktok-product-images','sticker-images'=>[tx('上传图片或 ZIP','Upload an image or ZIP'),'.jpg,.jpeg,.png,.webp,.zip','JPG、PNG、WebP、ZIP'],
        'product-white-images'=>[tx('上传白底图或 ZIP','Upload a white-background image or ZIP'),'.jpg,.jpeg,.png,.webp,.zip','JPG、PNG、WebP、ZIP'],
        'briefs'=>[tx('上传 Brief','Upload brief'),'.zip,.pdf,.docx,.xlsx,.pptx,.txt,.jpg,.jpeg,.png,.webp','ZIP、PDF、DOCX、XLSX、PPTX、TXT、JPG、PNG、WebP'],
        'script-files'=>[tx('上传脚本文件','Upload script files'),'.zip,.pdf,.docx,.xlsx,.pptx,.txt,.jpg,.jpeg,.png,.webp','ZIP、PDF、DOCX、XLSX、PPTX、TXT、JPG、PNG、WebP'],
        default=>[tx('上传素材','Upload media'),'.jpg,.jpeg,.png,.webp,.mp4,.webm,.mov','JPG、PNG、WebP、MP4、WebM、MOV'],
    };
    $products=media_product_options();
    $selected=rec_unsigned($_POST['product_id']??$scope['product']??'');
    $actionQuery=media_compact_actions($page)?['mode'=>'new']:[];
    $chunks=media_supports_chunks($page);
    ?>
    <section class="record-panel">
      <h2><?=h($heading)?></h2>
      <p class="record-hint"><?=h($formats)?> · <?php if ($chunks): ?>
        <?=tx('视频或 ZIP 最大 512 MB，大文件自动分片上传。','Videos or ZIP files up to 512 MB. Large files upload in parts.')?>
        <?php if (!media_compact_actions($page)) echo tx('图片最大 64 MB。','Images up to 64 MB.'); ?>
      <?php else: ?><?=tx('每个文件最大 64 MB','Up to 64 MB per file')?><?php endif; ?></p>
      <form class="record-form" action="<?=h(rec_url($page,$actionQuery))?>" method="post" enctype="multipart/form-data" data-product-upload
            <?php if ($chunks): ?>data-media-chunk="<?=media_chunk_bytes()?>" data-media-limit="<?=MEDIA_LARGE_LIMIT?>"<?php endif; ?>>
        <?=csrf_field()?>
        <input type="hidden" name="video_action" value="upload">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?=MEDIA_UPLOAD_LIMIT?>">
        <div class="field-grid">
          <label class="field"><?=tx('选择文件','Choose file')?><input type="file" name="media_file" accept="<?=h($accept)?>" required></label>
          <label class="field"><?=tx('商品','Product')?>
            <select name="product_id" required>
              <option value=""><?=tx('请选择商品','Choose a product')?></option>
              <?php foreach($products as $id=>$label): ?>
              <option value="<?=h($id)?>"<?=$selected===(int)$id?' selected':''?>><?=h($label)?></option>
              <?php endforeach; ?>
            </select>
          </label>
        </div>
        <?php if (!$products): ?>
          <p class="record-hint"><?=tx('请先添加商品，再上传文件。','Add a product before uploading a file.')?></p>
        <?php endif; ?>
        <div class="row-actions">
          <button class="record-button" type="submit" disabled><?=tx('上传','Upload')?></button>
          <span class="muted" data-upload-hint><?=tx('请选择商品和文件后上传。','Select a product and a file to upload.')?></span>
          <?php if ($chunks): ?>
            <progress data-media-progress hidden aria-label="<?=tx('上传进度','Upload progress')?>"></progress>
            <span role="status" data-media-status aria-live="polite"></span>
          <?php endif; ?>
        </div>
      </form>
      <?php if ($chunks): ?><script src="media-upload.js?v=1" defer></script><?php endif; ?>
    </section>
    <?php
}

function media_list(string $page,array $scope): void
{
    $query=$scope['query'];
    $embedded=$page==='script-files' && ($_GET['p']??null)==='scripts';
    $pageKey=$embedded?'media_pg':'pg';
    $navigation=$embedded?'scripts':$page;
    $compact=media_compact_actions($page);
    $products=media_product_options();
    [$filter,$params]=media_library_filter($page,$scope);
    $total=(int)rec_scalar("SELECT COUNT(*) FROM op_media_files f WHERE $filter",$params);
    $last=max(1,(int)ceil($total/MEDIA_BATCH_LIMIT));
    $current=min($last,max(1,rec_unsigned($_GET[$pageKey]??'')));
    $offset=($current-1)*MEDIA_BATCH_LIMIT;
    $rows=rec_all("SELECT f.*,p.name product_name FROM op_media_files f LEFT JOIN op_media_products p ON p.id=f.media_product_id
        WHERE $filter ORDER BY f.id DESC LIMIT ".MEDIA_BATCH_LIMIT.' OFFSET '.$offset,$params);
    ?>
    <section class="record-panel media-list">
      <div class="record-tools">
        <h2><?=$page==='reference-videos'?tx('参考视频','Reference videos'):tx('已上传文件','Uploaded files')?></h2>
        <form class="record-filter" method="get">
          <input type="hidden" name="p" value="<?=h($navigation)?>">
          <select name="product" aria-label="<?=tx('按商品筛选','Filter by product')?>" data-media-filter>
            <option value=""><?=tx('全部商品','All products')?></option>
            <?php foreach ($products as $id=>$label): ?>
              <option value="<?=h($id)?>"<?=$scope['product']===(int)$id?' selected':''?>><?=h($label)?></option>
            <?php endforeach; ?>
          </select>
          <noscript><button class="record-button secondary" type="submit"><?=tx('查看','View')?></button></noscript>
        </form>
      </div>
      <?php if ($compact || $rows): ?>
        <form method="post" action="<?=h(rec_url($page,$query+['pg'=>$current]))?>">
          <?=csrf_field()?>
          <?php if ($compact): ?>
          <div class="form-actions">
            <?=rec_link($page,tx('上传视频或 ZIP','Upload a video or ZIP'),$query+['mode'=>'new'],'record-button')?>
            <button class="record-button secondary" type="submit" name="video_action" value="single"<?=!$rows?' disabled':''?>><?=tx('单选下载','Download one')?></button>
            <button class="record-button secondary" type="submit" name="video_action" value="batch"<?=!$rows?' disabled':''?>><?=tx('批量下载','Batch download')?></button>
          </div>
          <?php else: ?>
          <input type="hidden" name="video_action" value="batch">
          <?php endif; ?>
      <?php endif; ?>
      <?php if (!$rows): ?>
        <div class="record-empty"><strong><?=$scope['product']!==null
            ? tx('该商品还没有上传文件。','No files for this product yet.')
            : tx('还没有上传文件。','No files uploaded yet.')?></strong></div>
      <?php else: ?>
          <div class="record-table-wrap"><table class="record-table">
            <thead><tr><th scope="col"><?=tx('选择','Select')?></th><th scope="col"><?=tx('文件名','Filename')?></th>
              <th scope="col"><?=tx('商品','Product')?></th>
              <th scope="col"><?=tx('大小','Size')?></th><th scope="col"><?=tx('上传日期','Uploaded')?></th>
              <?php if(!$compact): ?><th scope="col"><?=tx('操作','Actions')?></th><?php endif; ?>
            </tr></thead>
            <tbody>
              <?php foreach($rows as $row):
                  $id=(int)$row['id']; ?>
              <tr>
                <td><input type="checkbox" name="selected[]" value="<?=$id?>" aria-label="<?=h(tx('选择','Select').' '.$row['filename'])?>"></td>
                <td><?=$compact && media_previewable($row['content_type'])
                    ? rec_link($page,$row['filename'],$query+['view'=>$id,'pg'=>$current])
                    : h($row['filename'])?></td>
                <td><?=h($row['product_name']??tx('未分类','Uncategorized'))?></td>
                <td><?=h(number_format($row['bytes']/1048576,2))?> MB</td>
                <td><?=h(date('Y-m-d',(int)$row['uploaded_at']))?></td>
                <?php if (!$compact): ?>
                <td><div class="row-actions">
                  <?php if (media_previewable($row['content_type'])) echo rec_link($page,tx('预览','Preview'),$query+['view'=>$id,'pg'=>$current]); ?>
                  <?=rec_link($page,tx('下载','Download'),$query+['file'=>$id,'download'=>'1'])?>
                </div></td>
                <?php endif; ?>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php if (!$compact): ?>
          <div class="form-actions">
            <button class="record-button" type="submit"><?=tx('批量下载所选','Download selected')?></button>
            <span class="muted"><?=h(sprintf(tx('每批最多 20 个，合计不超过 %d MB。','Up to 20 files and %d MB per batch.'),media_batch_megabytes($page)))?></span>
          </div>
          <?php endif; ?>
      <?php endif; ?>
      <?php if ($compact || $rows): ?></form><?php endif; ?>
      <?php if ($last>1): ?>
        <nav class="record-pager">
          <?php if ($current>1) echo rec_link($navigation,tx('上一页','Previous'),$query+[$pageKey=>$current-1]); ?>
          <span><?=$current?> / <?=$last?></span>
          <?php if ($current<$last) echo rec_link($navigation,tx('下一页','Next'),$query+[$pageKey=>$current+1]); ?>
        </nav>
      <?php endif; ?>
    </section>
    <?php
}

function media_preview(string $page,array $query,array $row): void
{
    $file=$query+['file'=>(int)$row['id']];
    $url=rec_url($page,$file);
    $pg=rec_unsigned($_GET['pg']??'');
    ?>
    <section class="record-panel">
      <h2><?=h($row['filename'])?></h2>
      <p class="muted"><?=h(tx('商品','Product'))?> <?=h($row['product_name']??tx('未分类','Uncategorized'))?></p>
      <div class="media-preview">
        <?php if (str_starts_with($row['content_type'],'image/')): ?>
          <img src="<?=h($url)?>" alt="<?=h($row['filename'])?>">
        <?php elseif (str_starts_with($row['content_type'],'video/')): ?>
          <video src="<?=h($url)?>" controls playsinline preload="metadata"><?=tx('若浏览器无法播放，可以下载原文件。','Download the original if your browser cannot play it.')?></video>
        <?php endif; ?>
      </div>
      <div class="form-actions">
        <?=rec_link($page,tx('下载文件','Download file'),$file+['download'=>'1'],'record-button')?>
        <?=rec_link($page,tx('返回列表','Back to list'),$query+($pg>1?['pg'=>$pg]:[]),'record-button secondary')?>
      </div>
    </section>
    <?php
}
