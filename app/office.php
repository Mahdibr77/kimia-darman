<?php
declare(strict_types=1);

function op(string $name): string { return input('op','',$name,'hidden'); }
function navigation(): string {
    $links=['/management'=>'مدیریت','/manage/reports'=>'تحلیل فروش','/manage/inventory'=>'انبار','/manage/pricing'=>'قیمت‌گذاری','/manage/sales'=>'ارسال','/manage/support'=>'تیکت','/manage/finance'=>'مالی','/manage/content'=>'محتوا و ظاهر','/manage/seo'=>'سئوی سایت','/manage/services'=>'اتصالات و دستیار','/manage/operations'=>'سلامت','/manage/security'=>'دسترسی'];
    $role=$_SESSION['admin_role'];
    $s='<nav class="panel">';
    foreach($links as $url=>$label){
        if($role==='warehouse' && $url!=='/manage/inventory') continue;
        if($role==='sales' && !in_array($url,['/manage/sales','/manage/support'],true)) continue;
        if($role==='manager' && in_array($url,['/manage/finance','/manage/security','/manage/services','/manage/operations'],true)) continue;
        $s.='<a href="'.$url.'">'.$label.'</a>';
    }
    return $s.'<a href="/management/logout">خروج</a></nav>';
}
function panel(string $title,string $html): never { page($title,navigation().$html); }
function sales_report(): never {
    $s='<div data-refresh><small>به‌روزرسانی هر دقیقه • مبالغ به ریال • مبنا سفارش پرداخت‌شده</small></div>';
    $summary=row("SELECT coalesce(sum(total),0) AS sales,coalesce(sum(goods_cost+shipping_cost),0) AS costs,
         (SELECT coalesce(sum(amount),0) FROM ledger WHERE kind='expense' AND created_at>=date_trunc('month',now())) AS expenses
         FROM orders WHERE payment_status='paid' AND status<>'cancelled' AND created_at>=date_trunc('month',now())");
    $s.=card('خالص ماه جاری با هزینه‌های ثبت‌شده',number_format($summary['sales']-$summary['costs']-$summary['expenses']).' ریال • هزینه‌های جانبی '.number_format((int)$summary['expenses']));
    foreach(['day'=>'روز','month'=>'ماه','year'=>'سال'] as $unit=>$label){
        $rows=sql("SELECT date_trunc('$unit',created_at)::date AS period,count(*) AS count,sum(total) AS revenue,sum(total-goods_cost-shipping_cost) AS profit
            FROM orders WHERE payment_status='paid' AND status<>'cancelled' GROUP BY 1 ORDER BY 1 DESC LIMIT 12")->fetchAll();
        $max=max([1,...array_column($rows,'revenue')]);
        $chart='';
        foreach($rows as $r) $chart.='<div>'.$r['period'].' • '.$r['count'].' سفارش • فروش '.number_format((int)$r['revenue']).' • سود برآوردی '.number_format((int)$r['profit']).'<meter max="'.$max.'" value="'.$r['revenue'].'"></meter></div>';
        $s.=card('فروش برحسب '.$label,$chart?:'هنوز پرداختی ثبت نشده است.');
    }
    $s.=report('فروش ۳۰ روزه و پیشنهاد خرید ۱۴ روز آینده',['کالا','فروش','موجودی','پیشنهاد خرید'],sql("WITH sold AS (
        SELECT (item->>'id')::bigint AS pid,sum((item->>'qty')::int) AS units FROM orders o CROSS JOIN LATERAL jsonb_array_elements(o.items) item
        WHERE o.created_at>=now()-interval '30 days' AND o.status<>'cancelled' AND o.payment_status='paid' GROUP BY 1)
        SELECT p.name,coalesce(units,0) AS sold_qty,p.available,greatest(0,ceil(coalesce(units,0)*14.0/30)+p.reorder_at-p.available)
        FROM catalog p LEFT JOIN sold ON p.id=pid ORDER BY sold_qty DESC,p.name"));
    $s.=report('سبدهای رهاشده بیش از یک روز',['شناسه مشتری','ردیف‌ها','آخرین تغییر'],sql("SELECT id,jsonb_object_keys(cart),cart_time FROM customers WHERE cart_time<now()-interval '1 day' AND jsonb_typeof(cart)='object' LIMIT 100"));
    $s.=report('رویدادها',['شرح','زمان'],sql('SELECT message,created_at FROM notices WHERE customer_id IS NULL ORDER BY id DESC LIMIT 30'));
    panel('گزارش فروش و موجودی',$s);
}
function shipping_page(string $method): never {
    if($method==='POST'){
        if(post_text('op')==='rate'){
            $carrier=field('carrier');
            if(!isset(SHIPPING[$carrier])) fail();
            sql('INSERT INTO delivery_rates VALUES(?,?,?,?,?) ON CONFLICT(carrier,destination) DO UPDATE SET base=excluded.base,per_kg=excluded.per_kg,free_from=excluded.free_from',
                [$carrier,field('city',80),num('base'),num('kg',0,10000000),num('free')]);
        }elseif(post_text('op')==='status') order_state(num('id',1),field('status'));
        elseif(post_text('op')==='ship'){
            $id=num('id',1);
            db()->beginTransaction();
            $carrier=val("SELECT shipping_method FROM orders WHERE id=? AND status IN ('confirmed','processing') FOR UPDATE",[$id]);
            if(!in_array($carrier,['post','tipax'],true) || !service_ready($carrier)) fail();
            sql('INSERT INTO dispatch(kind,order_id) VALUES(?,?)',[$carrier,$id]);
            db()->commit();
        }
        else{
            $id=num('id',1);
            $o=row('SELECT * FROM orders WHERE id=?',[$id]);
            if(!$o || $o['status']==='cancelled') fail();
            $code=field('tracking',150);
            sql("INSERT INTO shipping_events(order_id,carrier,tracking_code,status) VALUES(?,?,?,'tracking')",[$id,$o['shipping_method'],$code]);
            if($o['customer_id']) notice($o['customer_id'],"رهگیری سفارش $id • ".$code);
        }
        go('/manage/sales');
    }
    $s=report('تعرفه‌های ریالی',['روش','مقصد','پایه','هر کیلو','رایگان از'],sql('SELECT * FROM delivery_rates'));
    $s.=card('تنظیم کرایه',form('/manage/sales',op('rate').select_box('carrier',SHIPPING).input('city','شهر یا * برای سایر مقصدها','*').input('base','پایه',0,'number').input('kg','هر کیلوگرم',0,'number').input('free','آستانه ارسال رایگان • صفر یعنی غیرفعال',0,'number'),'ذخیره'));
    foreach(sql('SELECT * FROM orders ORDER BY id DESC LIMIT 100') as $o){
        $id=$o['id'];$lines='';
        foreach(json_decode($o['items'],true) as $l) $lines.='<p>'.e($l['name']).' × '.$l['qty'].' • تخصیص بچ '.e(json_encode($l['lots']??[])).'</p>';
        if(service_ready($o['shipping_method']) && in_array($o['status'],['confirmed','processing'],true))
            $lines.=form('/manage/sales',op('ship'),'درخواست ثبت مرسوله از سرویس حمل',$id);
        $s.='<details class="card"><summary>سفارش '.$id.' • '.e($o['customer_name']).' • '.STATES[$o['status']].'</summary>'.e($o['phone'].' • '.$o['address'].' • '.$o['delivery']).$lines.'<a href="/manage/label?id='.$id.'">چاپ برچسب</a>'.
            form('/manage/sales',op('status').select_box('status',STATES,$o['status']),'تغییر وضعیت',$id).
            form('/manage/sales',op('tracking').input('tracking','کد رهگیری'),'ثبت رهگیری',$id).'</details>';
    }
    $s.=report('درخواست‌های سرویس حمل و پیامک',['شماره','نوع','سفارش','وضعیت'],sql('SELECT id,kind,order_id,state FROM dispatch ORDER BY id DESC LIMIT 100'));
    $s.=report('سفارش‌های دریافتی بازارها • نیازمند بررسی و ثبت محلی',['منبع','مرجع','اقلام'],sql('SELECT provider,remote_id,items FROM imports ORDER BY created_at DESC LIMIT 100'));
    panel('سفارش‌ها و ارسال',$s);
}
function finance(string $method): never {
    if($method==='POST'){
        $op=field('op');
        db()->beginTransaction();
        if($op==='expense'){
            sql("INSERT INTO ledger(kind,amount,reference) VALUES('expense',?,?)",[num('amount',1),'expense:'.field('reference',150)]);
        }elseif($op==='coupon'){
            sql('INSERT INTO coupons VALUES(?,?,?,?)',[field('code',60),num('percent',1,100),num('remaining',1,100000),field('expires',10)]);
        }elseif(in_array($op,['limit','deposit'],true)){
            $cid=num('id',1);$amount=num('amount',$op==='limit'?0:1);
            if($op==='limit'){
                if(!val('UPDATE customers SET credit_limit=? WHERE id=? AND debt<=? RETURNING id',[$amount,$cid,$amount])) fail();
                audit('credit_limit',"$cid • $amount");
            }else{
                sql("INSERT INTO ledger(customer_id,kind,amount,reference) VALUES(?,'deposit',?,?)",[$cid,$amount,'receipt:'.field('reference',150)]);
                sql('UPDATE customers SET wallet=wallet+? WHERE id=?',[$amount,$cid]);
                notice($cid,'واریز به کیف پول '.number_format($amount).' ریال');
            }
        }elseif(in_array($op,['paid','refund'],true)){
            $id=num('id',1);$o=row('SELECT * FROM orders WHERE id=? FOR UPDATE',[$id]);
            if(val("SELECT id FROM payment_transactions WHERE order_id=? AND status='pending'",[$id])) fail('یک پرداخت در جریان است.',409);
            if(!$o || $o['status']==='cancelled' || $o['payment_method']==='wallet') fail('تراکنش قابل ثبت نیست.',409);
            $paid=$op==='paid';
            if($o['payment_status']!==($paid?'unpaid':'paid') || num('amount')!==$o['total']) fail('مبلغ یا وضعیت با سفارش تطابق ندارد.',409);
            $ref=field('reference',150);$cid=$o['customer_id'];
            $state=$paid?'paid':'refunded';
            sql('INSERT INTO ledger(customer_id,order_id,kind,amount,reference) VALUES(?,?,?,?,?)',[$cid,$id,$state,$paid?$o['total']:-$o['total'],'receipt:'.$ref]);
            sql('INSERT INTO payment_transactions(order_id,provider,provider_reference,amount,status) VALUES(?,?,?,?,?)',[$id,'manual',$ref,$o['total'],$state]);
            sql('UPDATE orders SET payment_status=?,shipping_cost=?,updated_at=now() WHERE id=?',[$state,num('cost',0,1000000000000,$o['shipping_cost']),$id]);
            if($paid) award_points($id);
            if($paid && $o['payment_method']==='credit') sql('UPDATE customers SET debt=debt-? WHERE id=?',[$o['total'],$cid]);
            if($cid && !$paid && $o['reward']) sql('UPDATE customers SET points=points-? WHERE id=?',[$o['reward'],$cid]);
            if($cid) notice($cid,"تغییر وضعیت پرداخت سفارش $id • ".$state);
        }else fail();
        db()->commit();
        go('/manage/finance');
    }
    $s='<a href="/manage/export">خروجی دفتر مالی CSV</a>';
    $s.=report('حساب مشتریان',['شناسه','نام','اعتبار','بدهی','کیف پول'],sql('SELECT id,full_name,credit_limit,debt,wallet FROM customers ORDER BY id DESC LIMIT 200'));
    $s.=card('اعتبار و کیف پول',form('/manage/finance',select_box('op',['limit'=>'تعیین سقف اعتبار','deposit'=>'واریز تأییدشده به کیف پول']).input('id','شناسه مشتری','','number').input('amount','ریال','','number').input('reference','شماره رسید واریز','','text',''),'ثبت'));
    $s.=card('ثبت سند دستی پس از تطبیق با بانک • این فرم پول منتقل نمی‌کند',form('/manage/finance',select_box('op',['paid'=>'وصول یا تسویه بدهی','refund'=>'ثبت بازپرداخت انجام‌شده']).input('id','شماره سفارش','','number').input('amount','مبلغ دقیق به ریال','','number').input('cost','هزینه واقعی حمل','','number','').input('reference','شماره سند یکتا'),'ثبت سند'));
    $s.=card('هزینه جانبی',form('/manage/finance',op('expense').input('reference','شماره سند و شرح').input('amount','ریال','','number'),'ثبت هزینه'));
    $s.=card('کد تخفیف',form('/manage/finance',op('coupon').input('code','کد').input('percent','درصد',1,'number').input('remaining','تعداد مصرف',1,'number').input('expires','آخرین روز','','date'),'ایجاد'));
    $s.=report('پرداخت‌ها',['سفارش','سرویس','مرجع','مبلغ','وضعیت'],sql('SELECT order_id,provider,provider_reference,amount,status FROM payment_transactions ORDER BY id DESC LIMIT 100'));
    $s.=report('مغایرت مبلغ پرداخت با سفارش',['سفارش','مبلغ','پرداخت ثبت‌شده'],sql("SELECT o.id,o.total,coalesce(sum(t.amount),0) FROM orders o LEFT JOIN payment_transactions t ON t.order_id=o.id AND t.status='paid' WHERE o.payment_status='paid' AND o.payment_method<>'wallet' GROUP BY o.id HAVING o.total<>coalesce(sum(t.amount),0)"));
    panel('مدیریت مالی',$s);
}
function export_ledger(): never {
    header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename=ledger.csv');
    $f=fopen('php://output','w');fwrite($f,"\xEF\xBB\xBF");
    fputcsv($f,['id','customer','order','kind','amount_IRR','reference','time']);
    foreach(sql('SELECT * FROM ledger ORDER BY id') as $r) fputcsv($f,$r);
    exit;
}
function support(string $method): never {
    if($method==='POST'){
        $cid=val('UPDATE tickets SET reply=? WHERE id=? RETURNING customer_id',[field('reply',2000),num('id',1)]);
        if($cid) notice($cid,'پاسخ درخواست شما ثبت شد.');
        go('/manage/support');
    }
    $s='';
    foreach(sql('SELECT * FROM tickets ORDER BY id DESC LIMIT 100') as $t)
        $s.=card($t['kind'].' • مشتری '.$t['customer_id'],e($t['message']).form('/manage/support',input('reply','پاسخ',$t['reply']),'ارسال پاسخ',$t['id']));
    panel('پشتیبانی و مرجوعی',$s?:'درخواستی ثبت نشده است.');
}
