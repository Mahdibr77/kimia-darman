<?php
declare(strict_types=1);

function order_xml(ZipArchive $zip,string $entry): SimpleXMLElement {
    $stat=$zip->statName($entry);
    if(!$stat || $stat['size']>1000000) fail('اندازه داده‌های اکسل بیش از حد مجاز است.');
    $xml=$zip->getFromName($entry,1000001);
    if(!$xml || str_contains($xml,"\0") || stripos($xml,'<!DOCTYPE')!==false) fail('ساختار اکسل معتبر نیست.');
    $node=@simplexml_load_string($xml,SimpleXMLElement::class,LIBXML_NONET);
    if($node===false) fail('ساختار اکسل معتبر نیست.');
    return $node;
}
function import_rows(array $file): Generator {
    if(($file['error']??1)!==UPLOAD_ERR_OK || $file['size']>1000000 || !is_uploaded_file($file['tmp_name'])) fail('فایل باید زیر یک مگابایت باشد.');
    $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
    if($ext==='csv'){
        $h=fopen($file['tmp_name'],'r');
        while($r=fgetcsv($h,0,',','"','')) yield $r;
        fclose($h);
        return;
    }
    if($ext!=='xlsx') fail('فقط CSV یا XLSX');
    $zip=new ZipArchive();
    if($zip->open($file['tmp_name'],ZipArchive::RDONLY)!==true) fail('فایل اکسل معتبر نیست.');
    $shared=[];
    if($zip->locateName('xl/sharedStrings.xml')!==false){
        $strings=order_xml($zip,'xl/sharedStrings.xml');
        foreach($strings->si as $v) $shared[]=(string)$v->t;
    }
    $sheet=order_xml($zip,'xl/worksheets/sheet1.xml');
    $zip->close();
    foreach($sheet->sheetData->row as $r){
        $out=[];
        foreach($r->c as $cell){
            if(!preg_match('/^([AB])[0-9]+$/D',(string)$cell['r'],$m)) continue;
            if(isset($cell->f)) fail('ستون‌های شناسه و تعداد نباید فرمول داشته باشند.');
            $out[$m[1]==='A'?0:1]=match((string)$cell['t']){
                's'=>$shared[(int)$cell->v]??'',
                'inlineStr'=>(string)$cell->is->t,
                default=>(string)$cell->v
            };
        }
        if($out) yield $out;
    }
}
