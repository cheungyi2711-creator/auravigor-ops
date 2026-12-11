<?php
declare(strict_types=1);

function media_file_handle(array $row)
{
    if (!preg_match('/^[a-f0-9]{40}\.bin$/D',$row['disk_name'])) return false;
    $path=media_folder().'/'.$row['disk_name'];
    if (!is_file($path) || is_link($path)) return false;
    $handle=@fopen($path,'rb');
    if ($handle===false) return false;
    $stat=fstat($handle);
    if ($stat===false || $stat['size']!==(int)$row['bytes']) {
        fclose($handle);
        return false;
    }
    return $handle;
}

function media_response(string $type,string $name,int $length,bool $attachment): void
{
    session_write_close();
    while (ob_get_level()>0 && ob_end_clean()) {}
    ini_set('zlib.output_compression','0');
    $fallback=preg_replace('/[^A-Za-z0-9._-]/','_',$name);
    header('Cache-Control: private, no-store, no-transform, max-age=0');
    header('Content-Type: '.$type);
    header('Content-Length: '.$length);
    header('Content-Disposition: '.($attachment?'attachment':'inline').'; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name));
}

function media_send_file(array $row,$handle,bool $attachment): never
{
    $size=(int)$row['bytes'];
    $start=0;
    $end=$size-1;
    $range=$_SERVER['HTTP_RANGE']??null;
    if ($range!==null) {
        if (preg_match('/^bytes=(\d*)-(\d*)$/D',trim($range),$match) &&
            ($match[1]!=='' || $match[2]!=='')) {
            $start=$match[1]==='' ? max(0,$size-(int)$match[2]) : (int)$match[1];
            if ($match[1]!=='' && $match[2]!=='') $end=min($end,(int)$match[2]);
        } else {
            $start=$size;
        }
        if ($start>$end) {
            fclose($handle);
            http_response_code(416);
            header('Content-Range: bytes */'.$size);
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    $length=$end-$start+1;
    header('Accept-Ranges: bytes');
    media_response($row['content_type'],$row['filename'],$length,$attachment);
    if ($_SERVER['REQUEST_METHOD']!=='HEAD') {
        fseek($handle,$start);
        $output=fopen('php://output','wb');
        stream_copy_to_stream($handle,$output,$length);
        fclose($output);
    }
    fclose($handle);
    exit;
}

function media_download_one(string $page,array $scope,mixed $selected): never
{
    if (!is_array($selected) || count($selected)!==1) {
        throw new DomainException(tx('请选择一个文件下载。','Select one file to download.'));
    }
    $row=media_find($page,$scope,rec_unsigned(reset($selected)));
    if (!$row || !($handle=media_file_handle($row))) {
        throw new DomainException(tx('所选文件已不可用。','The selected file is no longer available.'));
    }
    media_send_file($row,$handle,true);
}

function media_download_selected(string $page,array $scope,mixed $selected): never
{
    if (!is_array($selected) || !$selected || count($selected)>MEDIA_BATCH_LIMIT) {
        throw new DomainException(tx('请勾选 1 到 20 个文件。','Select between 1 and 20 files.'));
    }
    $ids=[];
    foreach ($selected as $item) {
        $id=rec_unsigned($item);
        if (!$id) throw new DomainException(tx('所选文件无效。','The file selection is invalid.'));
        $ids[$id]=$id;
    }
    $params=implode(',',array_fill(0,count($ids),'?'));
    [$filter,$scopeParams]=media_library_filter($page,$scope);
    $rows=rec_all("SELECT f.* FROM op_media_files f WHERE $filter AND f.id IN ($params) ORDER BY f.id",
        [...$scopeParams,...array_values($ids)]);
    if (count($rows)!==count($ids)) {
        throw new DomainException(tx('部分文件不在当前素材库。','Some of the selected files do not belong to this library.'));
    }
    $megabytes=media_batch_megabytes($page);
    if (array_sum(array_column($rows,'bytes'))>$megabytes*1048576) {
        throw new DomainException(sprintf(tx('所选文件合计超过 %d MB，请分批下载。','The selection exceeds %d MB. Download in smaller batches.'),$megabytes));
    }
    media_send_zip($rows,$page.'-'.date('Ymd').'.zip');
}

function media_send_zip(array $rows,string $downloadName): never
{
    // ZIP32 store mode. Plain file bytes are copied directly from disk.
    $files=[];
    $directory='';
    $offset=0;
    try {
        foreach ($rows as $row) {
            $handle=media_file_handle($row);
            if (!$handle) throw new DomainException(tx('部分文件已不可用。','Some of the selected files are no longer available.'));
            $name=$row['id'].'-'.$row['filename'];
            $bytes=(int)$row['bytes'];
            $crc=(int)hexdec($row['crc']);
            $date=getdate((int)$row['uploaded_at']);
            $dosDay=(max(1980,$date['year'])-1980)<<9 | $date['mon']<<5 | $date['mday'];
            $dosTime=$date['hours']<<11 | $date['minutes']<<5 | intdiv($date['seconds'],2);
            $nameLength=strlen($name);
            $local=pack('VvvvvvVVVvv',0x04034b50,20,0x800,0,$dosTime,$dosDay,$crc,$bytes,$bytes,$nameLength,0).$name;
            $directory.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0x800,0,$dosTime,$dosDay,
                $crc,$bytes,$bytes,$nameLength,0,0,0,0,0,$offset).$name;
            $files[]=['header'=>$local,'handle'=>$handle,'bytes'=>$bytes];
            $offset+=strlen($local)+$bytes;
        }
        $count=count($files);
        $end=pack('VvvvvVVv',0x06054b50,0,0,$count,$count,strlen($directory),$offset,0);
        media_response('application/zip',$downloadName,$offset+strlen($directory)+strlen($end),true);
        $output=fopen('php://output','wb');
        foreach ($files as $file) {
            fwrite($output,$file['header']);
            stream_copy_to_stream($file['handle'],$output,$file['bytes']);
        }
        fwrite($output,$directory.$end);
        fclose($output);
    } finally {
        foreach ($files as $file) fclose($file['handle']);
    }
    exit;
}
