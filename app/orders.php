<?php
declare(strict_types=1);
const SHIPPING=['post'=>'پست','tipax'=>'تیپاکس','city_courier'=>'پیک شهری'];
const STATES=['pending'=>'در انتظار','confirmed'=>'تأیید شده','processing'=>'آماده‌سازی','shipped'=>'ارسال شده','completed'=>'تکمیل شده','cancelled'=>'لغو شده'];

function floor_price(array $p): int { return intdiv($p['cost']*(100+$p['floor_pct'])+99,100); }
function unit_price(array $p,int $qty,array $c): int {
    $price=(int)$p['retail_price'];
    if(($c['wholesale_status']??'')==='approved'){
        if($p['wholesale_price']>0 && $qty>=$p['min_wholesale_qty']) $price=min($price,$p['wholesale_price']);
        $tier=val('SELECT price FROM rates WHERE product_id=? AND minimum<=? AND (customer_id=? OR customer_id IS NULL)
            ORDER BY customer_id NULLS LAST,minimum DESC LIMIT 1',[$p['id'],$qty,$c['id']]);
        if($tier!==false) $price=min($price,(int)$tier);
    }
    return max($price,floor_price($p));
}
function cart_save(array $cart): void {
    if(count($cart)>100) fail('حداکثر ۱۰۰ ردیف سفارش مجاز است.');
    $_SESSION['cart']=$cart;
    if($c=customer()) sql('UPDATE customers SET cart=?,cart_time=now() WHERE id=?',[json_encode($cart),$c['id']]);
}
function cart_lines(array $c,bool $lock=false): array {
    $cart=$_SESSION['cart']??[];
    ksort($cart,SORT_NUMERIC);
    $lines=[];
    foreach($cart as $id=>$qty){
        if($lock) sql('SELECT id FROM products WHERE id=? FOR UPDATE',[$id]);
        $p=row('SELECT * FROM catalog WHERE id=? AND active',[$id]);
        if($p && $p['price_text']!=='') fail('قیمت این کالا نیاز به استعلام دارد. ابتدا آن را از سبد حذف کنید.',409);
        if(!$p || $qty<1 || $qty>100000 || $qty>$p['available']) fail('موجودی سبد تغییر کرده است. تعداد را در سبد اصلاح کنید.',409);
        $lines[]=['id'=>$id,'name'=>$p['name'],'qty'=>$qty,'unit_price'=>unit_price($p,$qty,$c),'grams'=>$p['grams'],'cost'=>$p['cost'],'floor'=>floor_price($p)];
    }
    return $lines;
}
function move_stock(int $id,int $delta,string $reason,string $reference,string $note=''): void {
    $ok=val('UPDATE products SET stock=stock+?,updated_at=now() WHERE id=? AND stock+?>=0 RETURNING id',[$delta,$id,$delta]);
    if(!$ok) fail('موجودی کافی نیست.',409);
    sql('INSERT INTO stock_movements(product_id,quantity_delta,reason,reference,note) VALUES(?,?,?,?,?)',[$id,$delta,$reason,$reference,$note]);
}
function allocate(int $id,int $quantity,int $order): array {
    // Products are locked in id order. Dated lots go first, then untracked stock.
    $alloc=[];
    foreach(sql('SELECT * FROM lots WHERE product_id=? AND quantity>0 AND (expires IS NULL OR expires>=CURRENT_DATE) ORDER BY expires NULLS LAST,id FOR UPDATE',[$id]) as $lot){
        $take=min($quantity,$lot['quantity']);
        sql('UPDATE lots SET quantity=quantity-? WHERE id=?',[$take,$lot['id']]);
        $alloc[$lot['id']]=$take;
        $quantity-=$take;
        if(!$quantity) break;
    }
    move_stock($id,-($quantity+array_sum($alloc)),'sale',"order-$order",json_encode($alloc));
    return $alloc;
}
function checkout(): never {
    check_csrf();
    $name=field('name',180); $phone=field('phone',40); $address=field('address',1500);
    $carrier=field('shipping',30); $city=field('city',80,false);
    $method=post_text('payment')?:'manual';
    if(!isset(SHIPPING[$carrier]) || !in_array($method,['wallet','credit','manual'],true)) fail();
    if(empty($_SESSION['cart'])) fail('سبد خالی است.');
    if(post_text('preview')!=='1') throttle('checkout:'.($_SESSION['customer_id']??$phone),20);
    db()->beginTransaction();
    $c=isset($_SESSION['customer_id']) ? row('SELECT * FROM customers WHERE id=? AND is_active FOR UPDATE',[$_SESSION['customer_id']]):[];
    $cid=$c['id']??null;
    $wholesale=($c['wholesale_status']??'')==='approved';
    $lines=cart_lines($c,true);
    $sum=$cost=$floor=$weight=0;
    foreach($lines as $line){
        $sum+=$line['unit_price']*$line['qty'];
        $floor+=$line['floor']*$line['qty'];
        $cost+=$line['cost']*$line['qty'];
        $weight+=$line['grams']*$line['qty'];
    }
    if(!is_int($sum) || $sum>1000000000000000) fail();
    $voucher=field('coupon',60,false); $discount=0;
    if($voucher!==''){
        $pct=val('UPDATE coupons SET remaining=remaining-1 WHERE code=? AND remaining>0 AND expires>=CURRENT_DATE RETURNING percent',[$voucher]);
        if(!$pct) fail('کد تخفیف نامعتبر یا منقضی است.');
        $discount=min($sum-$floor,intdiv($sum*$pct,100));
        if(!$discount) fail('این کد روی سبد فعلی قابل اعمال نیست.');
    }
    $rate=row("SELECT * FROM delivery_rates WHERE carrier=? AND destination IN (?, '*') ORDER BY (destination='*') LIMIT 1",[$carrier,$city]);
    $fee=0;
    if($rate && (!$rate['free_from'] || $sum-$discount<$rate['free_from'])) $fee=$rate['base']+intdiv($weight+999,1000)*$rate['per_kg'];
    $total=$sum-$discount+$fee;
    if(!is_int($total) || $total>1000000000000000) fail();
    if(post_text('preview')==='1'){
        db()->rollBack();
        $details='';
        foreach($lines as $l) $details.='<p>'.e($l['name']).' × '.$l['qty'].' • '.number_format($l['unit_price']*$l['qty']).'</p>';
        $fields='';
        foreach(['name','phone','address','shipping','city','delivery','payment','coupon'] as $k) $fields.=input($k,'',post_text($k),'hidden','');
        page('پیش‌فاکتور',card($name,$details.'تخفیف '.number_format($discount).' • کرایه '.($rate?number_format($fee):'توافقی').'<h2>جمع '.number_format($total).' ریال</h2><button onclick="print()">چاپ و ذخیره PDF</button>').
             form('/checkout',$fields.input('confirm_total','',$total,'hidden'),'تأیید و ثبت سفارش'));
    }
    if(post_text('confirm_total')!=='' && post_text('confirm_total')!==(string)$total) fail('مبلغ تغییر کرد. پیش‌فاکتور را دوباره بررسی کنید.',409);
    $paid='unpaid';
    if($method!=='manual'){
        if(!$cid || !$rate || post_text('confirm_total')!==(string)$total) fail('ابتدا هزینه نهایی را در پیش‌فاکتور تأیید کنید.',409);
        if($method==='credit'){
            if(!$wholesale || $c['debt']+$total>$c['credit_limit']) fail('سقف اعتبار کافی نیست.',409);
            sql('UPDATE customers SET debt=debt+? WHERE id=?',[$total,$cid]);
        }else{
            if($c['wallet']<$total) fail('مانده کیف پول کافی نیست.',409);
            sql('UPDATE customers SET wallet=wallet-? WHERE id=?',[$total,$cid]);
            $paid='paid';
        }
    }
    $id=val("INSERT INTO orders(customer_id,customer_name,phone,customer_type,shipping_method,address,items,total,reserved,freight,discount,coupon,payment_method,payment_status,goods_cost,delivery)
        VALUES(?,?,?,?,?,?,'[]',?,true,?,?,?,?,?,?,?) RETURNING id",
        [$cid,$name,$phone,$wholesale?'wholesale':'retail',$carrier,trim($city.' '.$address),$total,$fee,$discount,$voucher,$method,$paid,$cost,field('delivery',100,false)]);
    foreach($lines as &$line) $line['lots']=allocate((int)$line['id'],$line['qty'],$id);
    unset($line);
    sql('UPDATE orders SET items=? WHERE id=?',[json_encode($lines,JSON_THROW_ON_ERROR),$id]);
    if($method!=='manual') sql('INSERT INTO ledger(customer_id,order_id,kind,amount,reference) VALUES(?,?,?,?,?)',[$cid,$id,$method,$total,"order:$id"]);
    notice(null,"سفارش جدید شماره $id");
    if($cid) notice($cid,"سفارش $id ثبت شد.");
    if($cid) sql("UPDATE customers SET cart='{}',cart_time=NULL WHERE id=?",[$cid]);
    db()->commit();
    unset($_SESSION['cart']);
    $invoice=$cid?'<p><a href="/invoice?id='.$id.'">مشاهده صورتحساب و وضعیت پرداخت</a></p>':'';
    page('درخواست ثبت شد',$invoice.card("سفارش شماره $id",number_format($total).' ریال'.(!$rate?' • کرایه پس از هماهنگی مشخص می‌شود.':'').($method==='manual'?' • پرداخت آنلاین انجام نشده است.':'')));
}
// Call inside the same transaction as payment or fulfilment, in either order.
function award_points(int $id): void {
    $r=row("UPDATE orders SET reward=total/1000000 WHERE id=? AND customer_id IS NOT NULL AND status='completed'
        AND payment_status='paid' AND reward=0 AND total>=1000000 RETURNING customer_id,reward",[$id]);
    if($r) sql('UPDATE customers SET points=points+? WHERE id=?',[$r['reward'],$r['customer_id']]);
}
function order_state(int $id,string $status): void {
    if(!isset(STATES[$status])) fail();
    db()->beginTransaction();
    $o=row('SELECT * FROM orders WHERE id=? FOR UPDATE',[$id]);
    if(!$o || in_array($o['status'],['completed','cancelled'],true)) fail('وضعیت نهایی قابل تغییر نیست.',409);
    $cid=$o['customer_id'];
    if($cid) sql('SELECT id FROM customers WHERE id=? FOR UPDATE',[$cid]);
    if($o['status']==='shipped' && $status!=='completed') fail('سفارش ارسال‌شده فقط قابل تکمیل است.',409);
    if($status==='cancelled' && val("SELECT id FROM dispatch WHERE order_id=? AND kind IN ('post','tipax') AND state IN ('new','sent')",[$id])) fail('مرسوله به سرویس حمل ارجاع شده است.',409);
    if($status==='cancelled' && val("SELECT id FROM payment_transactions WHERE order_id=? AND status='pending'",[$id])) fail('ابتدا رسید پرداخت را بررسی کنید.',409);
    if($status==='cancelled' && $o['reserved']){
        if($o['status']==='shipped' || ($o['payment_status']==='paid' && $o['payment_method']!=='wallet')) fail('ابتدا مرجوعی یا بازپرداخت را بررسی کنید.',409);
        foreach(json_decode($o['items'],true) as $line){
            move_stock($line['id'],$line['qty'],'return',"cancel-$id");
            foreach($line['lots'] as $lot=>$qty) sql('UPDATE lots SET quantity=quantity+? WHERE id=?',[$qty,$lot]);
        }
        if($o['coupon']!=='') sql('UPDATE coupons SET remaining=remaining+1 WHERE code=?',[$o['coupon']]);
        if($o['payment_method']==='wallet'){
            sql('UPDATE customers SET wallet=wallet+? WHERE id=?',[$o['total'],$cid]);
            sql("UPDATE orders SET payment_status='refunded' WHERE id=?",[$id]);
        }
        if($o['payment_method']==='credit' && $o['payment_status']==='unpaid') sql('UPDATE customers SET debt=debt-? WHERE id=?',[$o['total'],$cid]);
        if($o['payment_method']!=='manual' && $o['payment_status']!=='refunded')
            sql("INSERT INTO ledger(customer_id,order_id,kind,amount,reference) VALUES(?,?,'cancel',?,?)",[$cid,$id,-$o['total'],"cancel:$id"]);
        sql('UPDATE orders SET reserved=false WHERE id=?',[$id]);
    }
    sql('UPDATE orders SET status=?,updated_at=now() WHERE id=?',[$status,$id]);
    award_points($id);
    if(service_ready('sms') && getenv('KIMIA_SEND_STATUS')==='1' && $status!==$o['status'])
        sql("INSERT INTO dispatch(kind,order_id) VALUES('sms',?)",[$id]);
    if($cid) notice($cid,"سفارش $id • ".STATES[$status]);
    db()->commit();
}
