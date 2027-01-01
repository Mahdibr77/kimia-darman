<?php
declare(strict_types=1);
// A redirect is never proof of payment. Ask the same configured adapter for the final receipt.
function payment_controls(array $order): string {
    if($order['status']==='cancelled' || $order['payment_status']!=='unpaid' || $order['total']<=0) return '';
    $s='';
    foreach(['payment_a','payment_b'] as $provider){
        if(!service_ready($provider)) continue;
        $selected=val("SELECT provider FROM payment_transactions WHERE order_id=? AND status='pending'",[$order['id']]);
        if($selected && $selected!==$provider) continue;
        $s.=form('/gateway',input('provider','',$provider,'hidden').select_box('action',['start'=>'پرداخت با '.SERVICES[$provider],'verify'=>'بررسی رسید پرداخت']),'ادامه',$order['id']);
    }
    return $s;
}
function gateway(): never {
    check_csrf();
    $cid=require_customer();
    $id=num('id',1);
    $provider=field('provider');
    $action=field('action');
    if(!in_array($action,['start','verify'],true) || !in_array($provider,['payment_a','payment_b'],true) || !service_ready($provider)) fail('درگاه فعال نیست.',503);
    throttle("pay:$cid:$id",10);
    db()->beginTransaction();
    $o=row('SELECT * FROM orders WHERE id=? AND customer_id=? FOR UPDATE',[$id,$cid]);
    if(!$o || $o['status']==='cancelled' || $o['payment_status']!=='unpaid' || $o['total']<=0) fail('امکان پرداخت وجود ندارد.',409);
    $pending=row("SELECT * FROM payment_transactions WHERE order_id=? AND status='pending' FOR UPDATE",[$id]);
    if($pending && $pending['provider']!==$provider) fail('پرداخت دیگری در جریان است.',409);
    if(!$pending && $action!=='start') fail('پرداختی آغاز نشده است.',409);
    if(!$pending){
        $pending=row("INSERT INTO payment_transactions(order_id,provider,provider_reference,amount,status) VALUES(?,?,?,?,'pending') RETURNING *",
            [$id,$provider,bin2hex(random_bytes(20)),$o['total']]);
    }
    db()->commit();
    $payload=['action'=>$action,'order_id'=>$id,'merchant_reference'=>$pending['provider_reference'],'amount'=>$o['total'],'currency'=>'IRR','return_url'=>origin().'/payment-return?id='.$id];
    try{$result=adapter($provider,$payload);}catch(Throwable){fail('پاسخ درگاه دریافت نشد. وضعیت رسید را بررسی کنید.',503);}
    if($action==='start'){
        $url=$result['redirect']??'';
        $host=getenv('KIMIA_'.strtoupper($provider).'_HOST');
        if(!$host || !is_string($url) || !str_starts_with($url,'https://') || !filter_var($url,FILTER_VALIDATE_URL) ||
            parse_url($url,PHP_URL_HOST)!==$host || parse_url($url,PHP_URL_USER)!==null) fail('آدرس پرداخت معتبر نیست.',502);
        go($url);
    }
    foreach(['order_id','amount','merchant_reference','currency'] as $key)
        if(($result[$key]??null)!==$payload[$key]) fail('اطلاعات رسید مطابقت ندارد.',409);
    db()->beginTransaction();
    $o=row('SELECT * FROM orders WHERE id=? AND customer_id=? FOR UPDATE',[$id,$cid]);
    if($o['payment_status']!=='unpaid' || !val("SELECT id FROM payment_transactions WHERE id=? AND status='pending' FOR UPDATE",[$pending['id']])) fail('قبلاً بررسی شده است.',409);
    if(($result['status']??'')==='failed'){
        sql("UPDATE payment_transactions SET status='failed' WHERE id=?",[$pending['id']]);
    }else{
        $ref=$result['receipt']??'';
        if(($result['status']??'')!=='paid' || !is_string($ref) || !preg_match('/^[a-zA-Z0-9._-]{1,120}$/D',$ref)) fail('هنوز پرداخت تأیید نشده است.',409);
        sql("INSERT INTO ledger(customer_id,order_id,kind,amount,reference) VALUES(?,?,'paid',?,?)",[$cid,$id,$o['total'],"$provider:$ref"]);
        sql("UPDATE payment_transactions SET status='paid',safe_metadata=? WHERE id=?",[json_encode(['receipt'=>$ref]),$pending['id']]);
        sql("UPDATE orders SET payment_status='paid',updated_at=now() WHERE id=?",[$id]);
        if($o['payment_method']==='credit') sql('UPDATE customers SET debt=debt-? WHERE id=?',[$o['total'],$cid]);
        award_points($id);
        notice($cid,"پرداخت سفارش $id تأیید شد.");
    }
    db()->commit();
    go('/invoice?id='.$id);
}
