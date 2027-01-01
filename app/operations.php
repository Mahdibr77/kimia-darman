<?php
declare(strict_types=1);
function operations(string $method,string $path): never {
    if($path==='/manage/log'){
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="jobs.log"');
        foreach(sql('SELECT * FROM jobs ORDER BY id DESC LIMIT 500') as $j) echo json_encode($j,JSON_UNESCAPED_UNICODE)."\n";
        exit;
    }
    if($method==='POST'){
        $kind=field('op');
        if(!in_array($kind,['backup','update','status'],true) || getenv('KIMIA_HOST_JOBS')!=='1') fail('عامل میزبان فعال نیست.',403);
        sql('INSERT INTO jobs(kind) VALUES(?)',[$kind]);
        go('/manage/operations');
    }
    $s=card('بررسی داخلی','پایگاه داده PostgreSQL • '.e(val('SELECT pg_size_pretty(pg_database_size(current_database()))')).' • فضای آزاد کانتینر '.number_format(disk_free_space('/')/1073741824,1).' GB • <a href="/healthz">وضعیت وب</a>');
    if(getenv('KIMIA_HOST_JOBS')==='1'){
        foreach(['status'=>'بررسی سلامت و نسخه','backup'=>'درخواست بکاپ','update'=>'به‌روزرسانی از main پس از بکاپ'] as $kind=>$label)
            $s.=form('/manage/operations',op($kind),$label);
    }else $s.='<p>برای بکاپ و به‌روزرسانی، عامل میزبان باید روی سرور فعال شود.</p>';
    $s.='<a href="/manage/log">دریافت گزارش عملیات</a><div data-refresh data-jobs></div>';
    $s.=report('صف عملیات',['شماره','نوع','وضعیت','گزارش','زمان'],sql('SELECT id,kind,state,detail,created_at FROM jobs ORDER BY id DESC LIMIT 50'));
    panel('سلامت و عملیات سرور',$s);
}
