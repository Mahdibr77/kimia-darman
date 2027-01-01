<?php
declare(strict_types=1);

function products_list(): array {
    return sql("SELECT id,concat('#',id,' • ',name,' • ',sku) FROM products ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
}
function barcode(): never {
    $id=(int)($_GET['id']??0);
    if(!val('SELECT id FROM products WHERE id=?',[$id])) fail('محصول یافت نشد.',404);
    $process=proc_open(['/usr/bin/zint','--barcode=20','--filetype=SVG','--direct','--data=KD-'.$id],
        [1=>['pipe','w'],2=>['file','/dev/null','a']],$pipes);
    if(!is_resource($process)) fail('ساخت بارکد ممکن نشد.',503);
    $svg=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if(proc_close($process)!==0 || !str_contains($svg,'<svg')) fail('خطای بارکد',503);
    header('Content-Type: image/svg+xml');
    echo $svg;
    exit;
}
function inventory(string $method): never {
    if($method==='POST'){
        $op=field('op');$pid=num('id',1);
        db()->beginTransaction();
        $p=row('SELECT * FROM products WHERE id=? FOR UPDATE',[$pid]);
        if(!$p) fail();
        if($op==='lot'){
            $serial=field('serial',120,false);
            $qty=num('quantity',1,1000000);
            if($serial!=='' && $qty!==1) fail('برای شماره سریال یکتا تعداد یک است.');
            $batch=field('batch',120);
            $lot=val('INSERT INTO lots(product_id,warehouse,batch,serial,manufactured,expires,quantity) VALUES(?,?,?,?,?,?,?) RETURNING id',
                [$pid,field('warehouse',120),$batch,$serial?:null,field('manufactured',10,false)?:null,field('expires',10,false)?:null,$qty]);
            move_stock($pid,$qty,'purchase',"lot-$lot",$batch);
        }elseif($op==='damage' || $op==='transfer'){
            $lot=num('lot',1); $qty=num('quantity',1,1000000);
            $r=row('SELECT * FROM lots WHERE id=? AND product_id=? AND quantity>=? FOR UPDATE',[$lot,$pid,$qty]);
            if(!$r) fail('بچ یا تعداد معتبر نیست.');
            if($op==='transfer'){
                $dest=field('warehouse',120);
                if($r['quantity']===$qty) sql('UPDATE lots SET warehouse=? WHERE id=?',[$dest,$lot]);
                else{
                    sql('UPDATE lots SET quantity=quantity-? WHERE id=?',[$qty,$lot]);
                    sql('INSERT INTO lots(product_id,warehouse,batch,manufactured,expires,quantity) VALUES(?,?,?,?,?,?)',
                        [$pid,$dest,$r['batch'],$r['manufactured'],$r['expires'],$qty]);
                }
                audit('transfer',"$lot • $qty • ".$r['warehouse'].' → '.$dest);
            }else{
                sql('UPDATE lots SET quantity=quantity-? WHERE id=?',[$qty,$lot]);
                move_stock($pid,-$qty,'correction',"lot-$lot",'آسیب‌دیده یا منقضی');
            }
        }else fail();
        db()->commit(); go('/manage/inventory');
    }
    $s=report('هشدار حد سفارش',['کالا','قابل فروش','حد سفارش'],sql('SELECT name,available,reorder_at FROM catalog WHERE available<=reorder_at AND active ORDER BY available'));
    $s.=report('سررسید انقضا',['محصول','بچ','انبار','تعداد','مهلت'],sql("SELECT p.name,batch,warehouse,quantity,CASE WHEN expires<CURRENT_DATE THEN 'منقضی' WHEN expires<=CURRENT_DATE+30 THEN 'تا ۳۰ روز' WHEN expires<=CURRENT_DATE+60 THEN 'تا ۶۰ روز' ELSE 'تا ۹۰ روز' END FROM lots JOIN products p ON p.id=product_id WHERE quantity>0 AND expires<=CURRENT_DATE+90 ORDER BY expires"));
    $products=products_list();
    $list=select_box('id',$products);
    $s.=card('بارکد داخلی','<form method="get" action="/manage/barcode">'.$list.'<button>نمایش و چاپ بارکد</button></form>');
    $s.='<label>اسکن با بارکدخوان یا ورود کد داخلی<input id="scan" type="text" placeholder="KD-123"></label>';
    $qty=input('quantity','تعداد',1,'number');
    $s.=card('ورود بچ جدید • افزایش موجودی',form('/manage/inventory',op('lot').$list.input('warehouse','انبار').input('batch','شماره بچ').input('serial','سریال یکتا','','text','').input('manufactured','تولید','','date','').input('expires','انقضا','','date','').$qty,'ورود به انبار'));
    $s.=report('موجودی انبارها',['شناسه بچ','محصول','انبار','بچ','سریال','تولید','انقضا','تعداد'],sql('SELECT l.id,p.name,warehouse,batch,serial,manufactured,expires,quantity FROM lots l JOIN products p ON p.id=product_id ORDER BY l.id DESC LIMIT 500'));
    $s.=card('انتقال یا خروج',form('/manage/inventory',$list.input('lot','شناسه بچ','','number').$qty.select_box('op',['transfer'=>'انتقال','damage'=>'خروج آسیب‌دیده یا منقضی']).input('warehouse','انبار مقصد برای انتقال','','text',''),'ثبت عملیات'));
    $s.=report('گردش کالا',['کالا','تغییر','دلیل','سند','توضیح','زمان'],sql('SELECT p.name,quantity_delta,reason,reference,note,m.created_at FROM stock_movements m JOIN products p ON p.id=product_id ORDER BY m.id DESC LIMIT 200'));
    panel('انبار و انقضا',$s);
}
function pricing(string $method): never {
    if($method==='POST'){
        $op=field('op');
        if($op==='group'){
            $pct=num('percent',-99,500);
            $category=field('category',160);
            sql("UPDATE products SET retail_price=greatest(ceil(cost::numeric*(100+floor_pct)/100),round(retail_price::numeric*(100+?::int)/100)),updated_at=now() WHERE category=? AND price_text='' AND retail_price<=1000000000000",[$pct,$category]);
        }elseif($op==='rate'){
            $customer=num('customer',0,1000000000,0)?:null;
            sql('INSERT INTO rates(product_id,customer_id,minimum,price) VALUES(?,?,?,?) ON CONFLICT(product_id,customer_id,minimum) DO UPDATE SET price=excluded.price',
                [num('id',1),$customer,num('minimum',1,100000),num('price',1)]);
        }elseif($op==='remove') sql('DELETE FROM rates WHERE id=?',[num('id',1)]);
        elseif($op==='policy'){
            $pid=num('id',1);$cost=num('cost');$margin=num('margin',0,500);$competitor=num('competitor');
            $auto=post_text('auto')==='1';
            $fx=num('fx',0,1000000000,0); $foreign=num('foreign',0,1000000,0);
            if($fx && $foreign) $cost=$fx*$foreign;
            if($cost>1000000000000) fail();
            $floor=intdiv($cost*(100+$margin)+99,100);
            db()->beginTransaction();
            $p=row('SELECT * FROM products WHERE id=? FOR UPDATE',[$pid]);
            if(!$p) fail();
            $price=max($floor,$auto && $competitor ? $competitor-1 : $p['retail_price']);
            sql('UPDATE products SET cost=?,floor_pct=?,competitor=?,auto_price=?,grams=?,reorder_at=?,uid=?,retail_price=?,min_wholesale_qty=?,updated_at=now() WHERE id=?',
                [$cost,$margin,$competitor,$auto?'true':'false',num('grams',0,1000000),num('reorder',0,1000000),field('uid',140,false),$price,num('minimum',1,100000),$pid]);
            db()->commit();
        }else fail();
        go('/manage/pricing');
    }
    $s=card('قیمت پلکانی و اختصاصی مشتری عمده',form('/manage/pricing',op('rate').select_box('id',products_list()).input('customer','شناسه مشتری • خالی برای همه عمده‌فروشان','','number','').input('minimum','از تعداد',1,'number').input('price','قیمت واحد به ریال','','number'),'ثبت نرخ'));
    foreach(sql('SELECT r.*,p.name FROM rates r JOIN products p ON p.id=r.product_id ORDER BY r.id DESC') as $r)
        $s.=form('/manage/pricing',op('remove').e($r['name']).' • مشتری '.($r['customer_id']??'همه').' • از '.$r['minimum'].' عدد • '.number_format($r['price']).' ریال ','حذف نرخ',$r['id']);
    $s.=card('تغییر گروهی قیمت خرده',form('/manage/pricing',op('group').input('category','عنوان دسته‌بندی نمایشی').input('percent','درصد تغییر از منفی ۹۹ تا ۵۰۰',0,'number'),'اعمال با رعایت کف قیمت'));
    foreach(sql('SELECT * FROM products ORDER BY id DESC') as $p){
        $floor=floor_price($p);
        $s.='<details class="card"><summary>'.e($p['name']).' • سود واحد '.number_format($p['retail_price']-$p['cost']).' • کف قیمت '.number_format($floor).' • پیشنهاد '.($p['competitor']?number_format(max($floor,$p['competitor']-1)):'نیازمند قیمت رقیب').'</summary>'.
            form('/manage/pricing',op('policy').input('cost','بهای خرید ریالی',$p['cost'],'number').input('foreign','قیمت ارزی صحیح • اختیاری','','number','').input('fx','نرخ تبدیل به ریال • در صورت تکمیل جایگزین بهای خرید می‌شود','','number','').
            input('margin','حداقل درصد سود روی خرید',$p['floor_pct'],'number').input('competitor','قیمت معتبر رقیب به ریال',$p['competitor'],'number').select_box('auto',[0=>'قیمت‌گذاری دستی',1=>'یک ریال زیر رقیب با رعایت کف'],(string)(int)$p['auto_price']).
            input('grams','وزن به گرم',$p['grams'],'number').input('minimum','حداقل تعداد عمده',$p['min_wholesale_qty'],'number').input('reorder','هشدار موجودی',$p['reorder_at'],'number').input('uid','شناسه اصالت یا تجهیزات',$p['uid'],'text',''),'ذخیره',$p['id']).'</details>';
    }
    $s.=report('تاریخچه قیمت خرده',['محصول','قدیم','جدید','زمان'],sql('SELECT p.name,before_price,after_price,changed_at FROM price_history h JOIN products p ON p.id=h.product_id ORDER BY h.id DESC LIMIT 100'));
    panel('قیمت‌گذاری و مشخصات کالا',$s);
}
