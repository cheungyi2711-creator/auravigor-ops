<?php
declare(strict_types=1);

const MEDIA_LARGE_LIMIT=512*1024*1024;

function media_supports_chunks(string $page): bool
{
    return in_array($page,['creator-videos','reference-videos','owned-assets','ai-assets'],true);
}

function media_chunk_bytes(): int
{
    // Leave room for multipart headers even on hosts with a small POST limit.
    if (!function_exists('ini_parse_quantity')) return 1024*1024;
    $upload=ini_parse_quantity(ini_get('upload_max_filesize'));
    $post=ini_parse_quantity(ini_get('post_max_size'));
    return min(4*1024*1024,$upload>0?$upload:PHP_INT_MAX,$post>0?max(1,$post-65536):PHP_INT_MAX);
}

function media_chunk_post(string $page): never
{
    // This route runs after the regular sign-in and CSRF checks. Keep the PHP
    // session lock until the offset (or the final receipt) has been saved.
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!media_supports_chunks($page)) {
            throw new DomainException(tx('此素材库不支持分片上传。','This library does not support chunked uploads.'));
        }
        $result=media_accept_chunk($page,media_scope());
    } catch (DomainException $e) {
        http_response_code(422);
        $result=['error'=>$e->getMessage()];
    }
    session_write_close();
    echo json_encode($result,JSON_THROW_ON_ERROR);
    exit;
}

function media_clean_chunks(string $folder): void
{
    $cutoff=time()-7200;
    foreach ($_SESSION['media_chunks']??[] as $id=>$entry) {
        if ($entry['time']<$cutoff) unset($_SESSION['media_chunks'][$id]);
    }
    // The session may already have expired. Only sweep private upload parts.
    foreach (glob($folder.'/upload-*.part')?:[] as $path) {
        if (preg_match('/^upload-[0-9a-f]{40}\.part$/D',basename($path)) &&
            !is_link($path) && is_file($path) && @filemtime($path)<$cutoff) @unlink($path);
    }
}

function media_accept_chunk(string $page,array $scope): array
{
    $product=media_upload_product($scope);
    if (!media_product_exists($product)) {
        throw new DomainException(tx('请选择有效的商品。','Select an available product.'));
    }
    $file=media_uploaded_file();
    $name=$file['name'];
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    $image=in_array($ext,['jpg','jpeg','png','webp'],true) && !media_compact_actions($page);
    if (strlen($name)>1024 || (!$image && !in_array($ext,['zip','mp4','mov','webm'],true))) {
        throw new DomainException(tx('请选择此素材库支持的文件。','Select a supported file for this library.'));
    }
    $id=$_POST['upload_id']??'';
    $rawOffset=$_POST['offset']??'';
    $offset=rec_unsigned($rawOffset);
    $total=rec_unsigned($_POST['file_size']??'');
    $limit=$image?MEDIA_UPLOAD_LIMIT:MEDIA_LARGE_LIMIT;
    $size=media_chunk_bytes();
    $bytes=filesize($file['tmp_name']);
    if (!is_string($id) || !preg_match('/^[0-9a-f]{32}$/D',$id) || (string)$offset!==$rawOffset ||
        $total<1 || $total>$limit || $offset>=$total || $offset%$size!==0 || $bytes!==min($size,$total-$offset)) {
        throw new DomainException(tx('文件大小或分片长度不正确，请重新选择文件。','Invalid file or part size. Select the file again.'));
    }

    $folder=media_folder(true);
    $meta=[$page,$product,$name,$total];
    if ($offset===0) media_clean_chunks($folder);
    $uploads=&$_SESSION['media_chunks'];
    $uploads??=[];
    $invalid=tx('上传已过期或文件顺序不符，请重新选择文件。','Expired upload or unexpected part. Select the file again.');
    if (!isset($uploads[$id])) {
        if ($offset!==0) throw new DomainException($invalid);
        $uploads[$id]=['meta'=>$meta,'part'=>bin2hex(random_bytes(20)),'next'=>0,'time'=>time()];
    }
    $entry=&$uploads[$id];
    if ($entry['meta']!==$meta || $entry['time']<time()-7200) throw new DomainException($invalid);
    $digest=hash_file('sha256',$file['tmp_name']);
    if ($digest===false) throw new RuntimeException('Could not read media chunk');
    // A response can get lost after the append or final database commit.
    if ($entry['next']===$offset+$bytes && hash_equals($entry['digest'],$digest)) {
        return $entry['receipt'];
    }
    if ($entry['next']!==$offset) throw new DomainException($invalid);

    $path=$folder.'/upload-'.$entry['part'].'.part';
    if (is_link($path)) throw new RuntimeException('Invalid media part path');
    $out=@fopen($path,$offset===0?'x+b':'r+b');
    if (!$out) {
        unset($uploads[$id]);
        throw new DomainException($invalid);
    }
    $next=$offset+$bytes;
    $receipt=['next'=>$next];
    try {
        try {
            $in=fopen($file['tmp_name'],'rb');
            if (!$in || fstat($out)['size']!==$offset || fseek($out,$offset)!==0 ||
                stream_copy_to_stream($in,$out)!==$bytes || !fflush($out) || fstat($out)['size']!==$next) {
                throw new DomainException(tx('分片保存失败，请重新选择文件。','Could not save the part. Select the file again.'));
            }
        } finally {
            if (is_resource($in)) fclose($in);
            fclose($out);
        }
        if ($next===$total) {
            clearstatcache(true,$path);
            media_store_file($page,$product,$path,$name,$total,true);
            $receipt['redirect']=rec_url($page,$scope['query']+['saved'=>'1']);
        }
    } catch (Throwable $e) {
        unset($uploads[$id]);
        if (is_file($path)) @unlink($path);
        throw $e;
    }
    $entry['time']=time();
    $entry['next']=$next;
    $entry['digest']=$digest;
    $entry['receipt']=$receipt;
    return $receipt;
}
