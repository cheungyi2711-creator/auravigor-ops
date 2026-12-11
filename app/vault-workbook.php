<?php
declare(strict_types=1);

function vault_xlsx_xml(PharData $file,string $name,bool $optional=false): ?SimpleXMLElement
{
    if ($optional && !isset($file[$name])) return null;
    if (!isset($file[$name]) || $file[$name]->getSize()>2000000) {
        throw new UnexpectedValueException('Invalid workbook entry');
    }
    $contents=$file[$name]->getContent();
    if (str_contains($contents,"\0") || !preg_match('//u',$contents) || stripos($contents,'<!DOCTYPE')!==false) {
        throw new UnexpectedValueException('Invalid workbook XML');
    }
    $xml=@simplexml_load_string($contents,SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    if ($xml===false) throw new UnexpectedValueException('Invalid workbook XML');
    return $xml;
}

function vault_xlsx_text(SimpleXMLElement $node): string
{
    return implode('',array_map(static fn(SimpleXMLElement $part)=>(string)$part,
        $node->xpath('./*[local-name()="t"] | ./*[local-name()="r"]/*[local-name()="t"]')?:[]));
}

function vault_xlsx_rows(PharData $file,int $sheet,array $strings): array
{
    $path='xl/worksheets/sheet'.$sheet.'.xml';
    $xml=vault_xlsx_xml($file,$path);
    $links=[];
    $rel=vault_xlsx_xml($file,'xl/worksheets/_rels/sheet'.$sheet.'.xml.rels',true);
    if ($rel!==null) {
        $targets=[];
        foreach ($rel->xpath('./*[local-name()="Relationship"]') as $link) {
            if ((string)$link['TargetMode']==='External') $targets[(string)$link['Id']]=(string)$link['Target'];
        }
        foreach ($xml->xpath('./*[local-name()="hyperlinks"]/*[local-name()="hyperlink"]') as $link) {
            $ref=preg_replace('/:.*/','',(string)$link['ref']);
            $id=(string)$link->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if (isset($targets[$id])) $links[$ref]=$targets[$id];
        }
    }
    $rows=[];
    foreach ($xml->xpath('./*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
        $cells=[];
        $urls=[];
        foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
            $ref=(string)$cell['r'];
            if (!preg_match('/^([A-Z]+)\d+$/D',$ref,$match)) continue;
            $type=(string)$cell['t'];
            $value=(string)($cell->xpath('./*[local-name()="v"]')[0]??'');
            $cells[$match[1]]=match($type) {
                's'=>$strings[(int)$value]??'',
                'inlineStr'=>isset($cell->is)?vault_xlsx_text($cell->is):'',
                default=>$value,
            };
            if (isset($links[$ref])) $urls[$match[1]]=$links[$ref];
        }
        if ($cells) $rows[]=['number'=>(int)$row['r'],'cells'=>$cells,'urls'=>$urls];
    }
    return $rows;
}

function vault_xlsx_url(string $value): bool
{
    return preg_match('~^https?://~i',$value)===1 && filter_var($value,FILTER_VALIDATE_URL)!==false;
}

function vault_read_bound_workbook(string $path): array
{
    $archive=new PharData($path,FilesystemIterator::SKIP_DOTS,null,Phar::ZIP);
    $shared=vault_xlsx_xml($archive,'xl/sharedStrings.xml',true);
    $strings=$shared===null ? [] : array_map('vault_xlsx_text',$shared->xpath('./*[local-name()="si"]')?:[]);
    $entries=[];
    foreach ([1,2,3] as $sheet) {
        $titles=[];
        $header=[];
        foreach (vault_xlsx_rows($archive,$sheet,$strings) as $row) {
            $cells=$row['cells'];
            if ($row['number']===1) {
                $header=$cells;
                continue;
            }
            if (trim(implode('',$cells))==='') continue;
            $entry=['title'=>'','login'=>'','password'=>'','url'=>'','note'=>'','category'=>''];
            $notes=[];
            if ($sheet===1) {
                $entry['category']=trim($cells['A']??'');
                $entry['title']=$entry['category'].' · '.trim($cells['B']??'');
                $entry['login']=$cells['C']??'';
                $entry['password']=$cells['D']??'';
                if (trim($cells['E']??'')!=='') $notes[]='电话：'.$cells['E'];
                if (trim($cells['F']??'')!=='') $notes[]=$cells['F'];
                $url=$row['urls']['B']??$row['urls']['F']??($cells['B']??'');
                if (vault_xlsx_url($url)) $entry['url']=$url;
            } elseif ($sheet===2) {
                $entry['category']='账号补充记录';
                $entry['title']=tx('账号补充记录','Account reference').' '.($row['number']-1);
                $entry['login']=$cells['B']??'';
                foreach (['A','C','D'] as $col) {
                    if (trim($cells[$col]??'')!=='') $notes[]=($header[$col]??$col).'：'.$cells[$col];
                }
            } else {
                $entry['category']='邮箱账号';
                $entry['title']=tx('邮箱账号','Email account');
                $entry['login']=$cells['A']??'';
                $entry['password']=$cells['B']??'';
            }
            $entry['note']=implode("\n",$notes);
            $title=$entry['title'];
            $titles[$title]=($titles[$title]??0)+1;
            if ($titles[$title]>1) $entry['title'].=' #'.$titles[$title];
            $entries[]=$entry;
        }
    }
    return $entries;
}
