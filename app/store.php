<?php
declare(strict_types=1);

function show_page(string $title,string $body): never {
    $theme=setting('theme','light')==='dark'?'dark':'light';
    $cart=array_sum($_SESSION['cart']??[]);
    echo '<!doctype html><html lang="fa" dir="rtl" data-theme="'.$theme.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.layout_meta($title).
        '<link rel="stylesheet" href="/shop.css"><script defer src="/shop.js"></script></head><body>'.
        '<div class="strip">کیمیا درمان • ارائه خدمات به سراسر کشور • پشتیبانی ۲۴ ساعته</div><header><a class="brand" href="/"><span>✚</span> کیمیا درمان</a>'.
        '<nav><a href="/">فروشگاه</a><a href="/account">حساب من</a><a href="/articles">مجله</a><a href="/compare">مقایسه</a><a href="/cart">سبد خرید ('.$cart.')</a><button id="theme" aria-label="تغییر حالت روشن یا تاریک">◐</button></nav></header>'.
        '<main><h1>'.e($title).'</h1>'.$body.'</main><footer>کیمیا درمان'.social_links().'</footer></body></html>';
    exit;
}
function product_tile(array $p,array $c,bool $detail=false,bool $comparison=false): string {
    $id=(int)$p['id'];
    $url='/product?id='.$id;
    $name=e($p['name']);
    $custom=$p['price_text']!=='';
    $stock=$p['available']>0;
    $picture=$p['picture']
        ? '<img '.($detail?'fetchpriority="high"':'loading="lazy"').' decoding="async" src="/image?id='.$id.'" alt="'.$name.'">'
        : '<svg class="box-icon" viewBox="0 0 64 64" aria-hidden="true"><path d="M8 19 32 6l24 13v26L32 58 8 45zM8 19l24 13 24-13M32 32v26M20 13l24 13v10"/></svg>';
    $price=$custom
        ? '<b class="price caption" dir="auto">'.e($p['price_text']).'</b>'
        : '<b class="price"><bdi dir="ltr">'.number_format(unit_price($p,1,$c)).'</bdi> <span>ریال</span></b>';
    $compare=form('/compare','',isset($_SESSION['compare'][$id])?'حذف از مقایسه':'مقایسه',$id);
    $watch=$custom?'':form('/account/watch','','پیگیری قیمت',$id);
    $quantity=$stock && !$custom?input('qty','تعداد',1,'number','min="1" max="'.min(100000,$p['available']).'" required'):'';
    if(!$detail){
        $action=$quantity!==''?form('/cart','','افزودن به سبد',$id):'<a class="tile-link" href="'.$url.'">مشاهده محصول <span aria-hidden="true">←</span></a>';
        return '<article class="card tile"><a class="photo" href="'.$url.'" aria-label="'.$name.'">'.$picture.'</a>'.
            '<div class="tile-body"><div class="tile-meta"><small title="موجودی '.$p['available'].' '.e($p['unit']).'" class="availability'.($stock?'':' empty').'">'.($stock?'موجود':'ناموجود').'</small>'.
            '<details class="tile-tools"><summary aria-label="گزینه‌های '.$name.'"><span aria-hidden="true">•••</span></summary>'.
            '<div>'.$compare.$watch.'</div></details></div>'.
            '<h2><a href="'.$url.'" title="'.$name.'">'.$name.'</a></h2>'.
            ($comparison?'<small>'.e($p['category']).'</small><p>'.e(excerpt($p['description'],130)).'</p>':'').
            '<div class="tile-foot">'.$price.$action.'</div></div></article>';
    }
    $buy=$quantity!==''?form('/cart',$quantity,'افزودن به سبد',$id):'';
    if($custom){
        $buy=$c?form('/account/ticket',input('kind','','استعلام قیمت','hidden').
            input('message','','استعلام قیمت محصول '.$p['name'].' (#'.$id.')','hidden'),'ارسال درخواست استعلام قیمت')
            :'<a class="btn" href="/account">ورود برای استعلام قیمت</a>';
    }
    return '<article class="card tile product-detail"><div class="photo">'.$picture.'</div>'.
        '<div class="tile-body"><small>'.e($p['category']).'</small><h2>'.$name.'</h2>'.
        '<p>'.nl2br(e($p['description'])).'</p><small>'.($stock?'موجودی '.$p['available'].' '.e($p['unit']):'ناموجود').'</small>'.
        $price.$buy.'<div class="actions">'.$compare.$watch.'</div></div></article>';
}
function normalized(string $s): string {
    return strtolower(strtr(trim($s),['ي'=>'ی','ك'=>'ک','‌'=>' ','أ'=>'ا','ۀ'=>'ه']));
}
function store_routes(string $path,string $method): void {
    $id=in_array($path,['/product','/image','/manage/document','/invoice','/manage/label','/payment-return'],true)?public_id():0;
    $c=customer();
    if($path==='/robots.txt' || preg_match('~^/sitemap(?:-[0-9]+)?\\.xml$~',$path)) site_map($path);
    if($path==='/articles') article_pages();
    if(preg_match('~^/category/([a-z0-9-]+)$~D',$path,$match)) category_page($match[1],$c);
    if($path==='/image' || $path==='/manage/document'){
        $doc=$path==='/manage/document';
        $file=row('SELECT * FROM files WHERE kind=? AND owner_id=?',[$doc?'document':'image',$id]);
        if(!$file || (!$doc && !val('SELECT id FROM products WHERE id=? AND active',[$id]))) fail('فایل یافت نشد.',404);
        if($doc) header('Content-Disposition: attachment; filename="document-'.(int)$id.'.'.($file['mime']==='application/pdf'?'pdf':'img').'"');
        header('Content-Type: '.$file['mime']);echo base64_decode($file['content']);exit;
    }
    if($path==='/product'){
        $p=row('SELECT * FROM catalog WHERE id=? AND active',[$id]);
        if(!$p) fail('محصول یافت نشد.',404);
        $s=public_product($p,$c);
        if($p['uid']) $s.='<p>شناسه ثبت‌شده محصول '.e($p['uid']).'</p>';
        if($p['price_text']==='' && ($c['wholesale_status']??'')==='approved'){
            $s.=report('قیمت عمده برحسب تعداد',['از تعداد','قیمت واحد به ریال'],sql('SELECT minimum,GREATEST(price,?::bigint) FROM rates WHERE product_id=? AND (customer_id IS NULL OR customer_id=?) ORDER BY minimum',[floor_price($p),$id,$c['id']]));
        }
        $s.='<h2>محصولات مرتبط</h2><div class="grid products">';
        foreach(sql('SELECT * FROM catalog WHERE active AND id<>? AND (category_id=? OR (category_id IS NULL AND category=?)) ORDER BY id DESC LIMIT 3',[$id,$p['category_id'],$p['category']]) as $other) $s.=product_tile($other,$c);
        page($p['name'],$s.'</div>');
    }
    if($path==='/compare'){
        if($method==='POST'){
            check_csrf();$pid=num('id',1);
            if(isset($_SESSION['compare'][$pid])) unset($_SESSION['compare'][$pid]);
            elseif(count($_SESSION['compare']??[])<4) $_SESSION['compare'][$pid]=true;
            else fail('حداکثر چهار محصول قابل مقایسه است.');
            go('/compare');
        }
        $s='<div class="grid products">';
        foreach($_SESSION['compare']??[] as $pid=>$_){
            $p=row('SELECT * FROM catalog WHERE active AND id=?',[$pid]);
            if($p) $s.=product_tile($p,$c,comparison:true);
        }
        page('مقایسه محصولات','برای حذف کالا، از منوی سه‌نقطه «حذف از مقایسه» را بزنید.'.$s.'</div>');
    }
    if($path==='/' && $method==='GET'){
        $q=is_string($_GET['q']??null)?normalized($_GET['q']):'';
        $s='<section class="hero"><div><small>خرید سازمانی</small><h2>'.e(setting('banner','تأمین تجهیزات پزشکی برای مراکز درمانی')).'</h2></div><a class="btn" href="/account">ورود به بخش خرید عمده ←</a></section>'.
            '<form class="search" action="/"><input aria-label="جست‌وجو" type="search" name="q" value="'.e($q).'" placeholder="نام، دسته‌بندی یا بارکد محصول"><button>جست‌وجو</button></form>'.category_nav().'<div class="grid products">';
        $page=listing_page();
        $offset=($page-1)*24;
        if($q===''){
            $rows=sql('SELECT * FROM catalog WHERE active ORDER BY id DESC LIMIT 25 OFFSET ?',[$offset])->fetchAll();
        }else{
            $rows=sql("SELECT p.* FROM catalog p LEFT JOIN categories c ON c.id=p.category_id AND c.active
                WHERE p.active AND strpos(lower(translate(concat_ws(' ',p.name,p.sku,p.category,c.name),'يکك‌أۀ','یکک اه')),?)>0
                ORDER BY p.id DESC LIMIT 25 OFFSET ?",[$q,$offset])->fetchAll();
        }
        if(!$rows && $page>1) fail('صفحه یافت نشد.',404);
        if($q==='') seo_listing('/',$page,setting('home_title')?:'فروشگاه کیمیا درمان',setting('home_desc')?:STORE_DESCRIPTION,array_slice($rows,0,24),'/product?id=');
        if(!$rows && $q!=='' && strlen($q)<80){
            foreach(sql('SELECT name FROM products WHERE active ORDER BY id DESC LIMIT 500') as $r){
                if(levenshtein($q,normalized($r['name']))<=2) $s.='<a href="/?q='.urlencode($r['name']).'">منظورتان '.e($r['name']).' بود؟</a>';
            }
        }
        foreach(array_slice($rows,0,24) as $p) $s.=product_tile($p,$c);
        $s.='</div>';
        if(!$rows) $s.=card('محصولی یافت نشد','عبارت دیگری جست‌وجو کنید.');
        $s.=pagination($q===''?'/':'/?q='.rawurlencode($q),$page,count($rows)>24);
        page('فروشگاه کیمیا درمان',$s);
    }
    if($path==='/checkout' && $method==='POST') checkout();
    if($path==='/cart'){
        $cart=$_SESSION['cart']??[];
        if($method==='POST'){
            check_csrf();$pid=num('id',1);$qty=num('qty',0,100000,1);
            $qty+=post_text('set')?0:($cart[$pid]??0);
            if($qty){
                $item=row('SELECT price_text,available FROM catalog WHERE id=? AND active',[$pid]);
                if($item && $item['price_text']!=='') fail('این کالا نیاز به استعلام قیمت دارد.',409);
                if(!$item || $qty>min(100000,$item['available'])) fail('تعداد بیش از موجودی است.',409);
            }
            if(!$qty) unset($cart[$pid]);else $cart[$pid]=$qty;
            cart_save($cart);go('/cart');
        }
        $s='';$sum=0;$blocked=false;
        foreach($cart as $pid=>$qty){
            $p=row('SELECT * FROM catalog WHERE id=? AND active',[$pid]);
            if(!$p || $p['price_text']!==''){
                $blocked=true;
                $s.=card($p['name']??'محصول غیرفعال',e($p['price_text']??'فروش متوقف شده است').
                    form('/cart',input('qty','',0,'hidden').input('set','',1,'hidden'),'حذف از سبد',$pid));
                continue;
            }
            $line=unit_price($p,$qty,$c)*$qty;$sum+=$line;
            $s.=card($p['name']??'محصول غیرفعال',number_format($line).' ریال '.(($p['available']??0)<$qty?' • کسری موجودی':'').
                form('/cart',input('qty','تعداد • صفر برای حذف',$qty,'number','min="0" required').input('set','',1,'hidden'),'به‌روزرسانی',$pid));
        }
        if($blocked) page('سبد خرید',$s.'برای ادامه، کالاهای بدون امکان خرید مستقیم را از سبد حذف کنید.');
        if(!$cart) page('سبد خرید','سبد شما خالی است.');
        $pay=['manual'=>'هماهنگی با فروش'];
        if($c) $pay+=['wallet'=>'کیف پول'];
        if(($c['wholesale_status']??'')==='approved') $pay+=['credit'=>'خرید اعتباری'];
        $addresses='';
        if($c) foreach(sql('SELECT address FROM customer_addresses WHERE customer_id=?',[$c['id']]) as $r) $addresses.='<option value="'.e($r['address']).'">';
        $fields=input('name','نام و نام خانوادگی',$c['full_name']??'').input('phone','شماره تماس',$c['phone']??'').input('city','شهر').
            input('address','نشانی','','text','required list="addresses"').'<datalist id="addresses">'.$addresses.'</datalist>'.select_box('shipping',SHIPPING).
            input('delivery','زمان پیشنهادی تحویل','','datetime-local','').input('coupon','کد تخفیف','','text','').select_box('payment',$pay).input('preview','',1,'hidden');
        page('سبد خرید',$s.card('جمع کالاها '.number_format($sum).' ریال',form('/checkout',$fields,'بررسی پیش‌فاکتور')));
    }
    if($path==='/payment-return'){
        // The provider redirect may arrive without the Strict session cookie.
        page('بازگشت از درگاه','<a class="btn" href="/invoice?id='.$id.'">باز کردن فاکتور برای بررسی رسید</a>');
    }
    if($path==='/invoice' || $path==='/manage/label'){
        $o=row('SELECT * FROM orders WHERE id=?',[$id]);
        if(!$o || ($path==='/invoice' && (!$c || $o['customer_id']!==$c['id']))) fail('سفارش یافت نشد.',404);
        $s=card($o['customer_name'],e($o['phone'].' • '.$o['address'].' • '.SHIPPING[$o['shipping_method']].' '.$o['delivery']));
        if($path==='/invoice'){
            foreach(json_decode($o['items'],true) as $line) $s.='<p>'.e($line['name']).' × '.$line['qty'].' • '.number_format($line['unit_price']).' ریال</p>';
            $s.='کرایه '.number_format($o['freight']).' • تخفیف '.number_format($o['discount']).' • جمع '.number_format($o['total']).' ریال • '.e($o['payment_status']);
        }
        if($path==='/invoice') $s.=payment_controls($o);
        page(($path==='/invoice'?'صورتحساب':'برچسب ارسال').' شماره '.$id,$s.'<p><button onclick="print()">چاپ و ذخیره PDF</button></p>');
    }
}
