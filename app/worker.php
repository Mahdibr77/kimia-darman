<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit;
require __DIR__.'/bootstrap.php';
require __DIR__.'/core.php';
require __DIR__.'/services.php';
require __DIR__.'/orders.php';

function sync_channel(string $channel): void {
    $after=0;
    do {
        $rows=sql("SELECT id,sku,name,CASE WHEN price_text='' THEN retail_price END AS retail_price,
            (active AND price_text='') AS active, CASE WHEN price_text='' THEN available ELSE 0 END AS available
            FROM catalog WHERE id>? AND sku IS NOT NULL ORDER BY id LIMIT 100",[$after])->fetchAll();
        $res=adapter($channel,['action'=>'catalog','currency'=>'IRR','products'=>$rows,'after'=>$after]);
        db()->beginTransaction();
        foreach($res['orders']??[] as $o){
            if(!is_string($o['id']??null) || strlen($o['id'])>160 || !is_array($o['items']??null)) throw new RuntimeException();
            $items=[];
            foreach($o['items'] as $item){
                if(!is_string($item['sku']??null)||!is_int($item['qty']??null)||$item['qty']<1) throw new RuntimeException();
                $items[]=['sku'=>$item['sku'],'qty'=>$item['qty']];
            }
            if($items) sql('INSERT INTO imports(provider,remote_id,items) VALUES(?,?,?) ON CONFLICT DO NOTHING',[$channel,$o['id'],json_encode($items,JSON_THROW_ON_ERROR)]);
        }
        foreach($res['prices']??[] as $quote){
            $price=$quote['price']??0;
            if(!is_int($price) || $price<1 || $price>1000000000000 || !is_string($quote['sku']??null)) continue;
            sql('UPDATE products SET competitor=?,retail_price=CASE WHEN auto_price AND price_text=\'\' THEN greatest(ceil(cost::numeric*(100+floor_pct)/100),?::bigint) ELSE retail_price END WHERE sku=?',
                [$price,$price-1,$quote['sku']]);
        }
        db()->commit();
        if($rows) $after=end($rows)['id'];
    }while(count($rows)===100);
}
function send_event(array $event): void {
    $order=row('SELECT id,phone,status,shipping_method,customer_name,address,delivery FROM orders WHERE id=?',[$event['order_id']]);
    $key=$event['kind'];
    if($key==='sms'){
        adapter('sms',['action'=>'status','event'=>$event['id'],'order'=>$order['id'],'phone'=>$order['phone'],'status'=>$order['status']]);
    }else{
        if($order['status']==='cancelled') throw new RuntimeException();
        $result=adapter($key,['action'=>'shipment','event'=>$event['id'],'order'=>$order]);
        $code=$result['tracking']??null;
        if(!is_string($code)||strlen($code)>150||$code==='') throw new RuntimeException();
        sql("INSERT INTO shipping_events(order_id,carrier,tracking_code,status) VALUES(?,?,?,'tracking')",[$order['id'],$key,$code]);
    }
}
function process_tick(): void {
    if(!val('SELECT pg_try_advisory_lock(734825)')) return;
    sql("DELETE FROM attempts WHERE started<now()-interval '1 day'");
    sql("DELETE FROM devices WHERE seen<now()-interval '12 hours'");
    foreach(['digikala','torob','basalam'] as $channel){
        $kind='sync_'.$channel;
        $minutes=(int)setting($kind,'0');
        if($minutes>0 && service_ready($channel))
            sql("INSERT INTO jobs(kind) SELECT ?::text WHERE NOT EXISTS(SELECT FROM jobs WHERE kind=? AND created_at>now()-?::int*interval '1 minute') ON CONFLICT DO NOTHING",[$kind,$kind,$minutes]);
    }
    foreach(sql("SELECT * FROM jobs WHERE kind IN ('sync_digikala','sync_torob','sync_basalam') AND state='queued' ORDER BY id LIMIT 3") as $job){
        $state='done';
        sql("UPDATE jobs SET state='running' WHERE id=?",[$job['id']]);
        try{sync_channel(substr($job['kind'],5));}
        catch(Throwable){
            if(db()->inTransaction())db()->rollBack();
            $state='failed';
            notice(null,'خطای همگام‌سازی '.$job['kind']);
        }
        sql('UPDATE jobs SET state=?,finished_at=now() WHERE id=?',[$state,$job['id']]);
    }
    foreach(sql("SELECT * FROM dispatch WHERE state='new' ORDER BY id LIMIT 10") as $event){
        $state='sent';
        try{send_event($event);}
        catch(Throwable){$state='failed';notice(null,'خطای سرویس '.$event['kind'].' سفارش '.$event['order_id']);}
        sql('UPDATE dispatch SET state=? WHERE id=?',[$state,$event['id']]);
    }
    if(setting('last_report')!==date('Y-m-d')){
        db()->beginTransaction();
        $summary=row("SELECT count(*) AS orders,coalesce(sum(total) FILTER (WHERE payment_status='paid'),0) AS paid FROM orders WHERE created_at>=CURRENT_DATE-1 AND created_at<CURRENT_DATE");
        $low=val('SELECT count(*) FROM catalog WHERE active AND available<=reorder_at');
        $exp=val('SELECT count(*) FROM lots WHERE quantity>0 AND expires<=CURRENT_DATE+90');
        notice(null,'گزارش دیروز • سفارش '.$summary['orders'].' • پرداخت '.number_format((int)$summary['paid']).' ریال • کمبود '.$low.' • بچ نزدیک انقضا یا منقضی '.$exp);
        sql("INSERT INTO notices(customer_id,message) SELECT id,'سبد خرید شما ذخیره شده است.' FROM customers WHERE cart_time BETWEEN now()-interval '2 days' AND now()-interval '1 day' AND cart NOT IN ('[]'::jsonb,'{}'::jsonb)");
        save_setting('last_report',date('Y-m-d'));
        db()->commit();
    }
}
try { process_tick(); echo "Scheduled checks passed\n"; }
catch(Throwable $err){fwrite(STDERR,'Worker failed '.get_class($err).' '.$err->getCode()."\n");exit(1);}
