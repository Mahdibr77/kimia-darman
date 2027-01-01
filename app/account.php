<?php
declare(strict_types=1);

function account_login(array $user): never {
    if(!$user || !$user['is_active']) fail('حساب در دسترس نیست.',401);
    sql('DELETE FROM attempts WHERE bucket=?',[hash('sha256','customer:'.$user['phone'])]);
    if(isset($_SESSION['customer_id']) && $_SESSION['customer_id']!==$user['id']) unset($_SESSION['cart']);
    $_SESSION['customer_id']=$user['id'];
    register_device('customer',$user['id']);
    $_SESSION['cart']=json_decode($user['cart'],true) ?: ($_SESSION['cart']??[]);
    notice($user['id'],'ورود جدید به حساب کاربری');
    go('/account');
}
function store_document(string $kind,int $id): void {
    $file=$_FILES['file']??null;
    if(!$file || $file['error']!==UPLOAD_ERR_OK || $file['size']>2000000 || !is_uploaded_file($file['tmp_name'])) fail('فایل معتبر تا ۲ مگابایت انتخاب کنید.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $data=file_get_contents($file['tmp_name']);
    if(in_array($mime,['image/jpeg','image/png','image/webp'],true)){
        $size=@getimagesizefromstring($data);
        if(!$size || $size[0]*$size[1]>12000000) fail();
        if($kind==='image'){
            $src=@imagecreatefromstring($data);
            if(!$src) fail();
            $img=imagescale($src,min(1080,$size[0]));
            ob_start(); imagewebp($img,null,82); $data=ob_get_clean(); $mime='image/webp';
        }
    }elseif($kind!=='document' || $mime!=='application/pdf') fail();
    sql('INSERT INTO files VALUES(?,?,?,?) ON CONFLICT(kind,owner_id) DO UPDATE SET mime=excluded.mime, content=excluded.content',[$kind,$id,$mime,base64_encode($data)]);
}
function account_routes(string $path,string $method): void {
    if(!str_starts_with($path,'/account')) return;
    $c=customer();
    if($method==='POST'){
        check_csrf();
        if($path==='/account/register' || $path==='/account/login' || $path==='/account/otp'){
            $phone=field('phone',11);
            if(!preg_match('/^09[0-9]{9}$/D',$phone)) fail('شماره همراه را با ارقام انگلیسی و ۰۹ وارد کنید.');
            throttle('customer:'.$phone);
            $pass=post_text('password');
            if($path==='/account/register'){
                if(strlen($pass)>72 || !preg_match('/\A.{10,}\z/su',$pass)) fail('گذرواژه حداقل ۱۰ نویسه و حداکثر ۷۲ بایت باشد.');
                if(service_ready('sms')){
                    if(post_text('otp')===''){
                        send_code('register',$phone);
                        page('تأیید شماره همراه',form('/account/register',input('phone','شماره همراه',$phone).
                            input('name','نام',field('name',180)).input('otp','کد پیامکی').input('password','گذرواژه را دوباره وارد کنید','','password'),'ایجاد حساب'));
                    }
                    if(!verify_code('register',$phone)) fail('کد منقضی شده یا صحیح نیست.',401);
                }
                $c=row("INSERT INTO customers(full_name,phone,password_hash) VALUES(?,?,?) RETURNING *",[field('name',180),$phone,password_hash($pass,PASSWORD_DEFAULT)]);
                account_login($c);
            }
            $user=row('SELECT * FROM customers WHERE phone=?',[$phone]);
            if($path==='/account/otp'){
                if(!post_text('otp')){
                    if($user) send_code('customer',$phone);
                    page('ورود پیامکی',form('/account/otp',input('phone','',$phone,'hidden').input('otp','کد ورود'),'ورود'));
                }
                if($user && verify_code('customer',$phone)) account_login($user);
            }elseif($user && $user['password_hash'] && password_verify($pass,$user['password_hash'])) account_login($user);
            fail('شماره یا اطلاعات ورود نادرست است.',401);
        }
        $id=require_customer();
        switch($path){
            case '/account/logout':
                if(post_text('all')) revoke_devices('customer',$id);
                logout_devices();session_regenerate_id(true);go('/');
            case '/account/wholesale':
                if($c['wholesale_status']==='approved') fail();
                db()->beginTransaction();
                if(!empty($_FILES['file']['name'])) store_document('document',$id);
                sql("UPDATE customers SET wholesale_status='pending',business_name=?, business_registration_no=? WHERE id=? AND wholesale_status<>'approved'",[field('business',220),field('registration',100),$id]);
                notice(null,"درخواست عمده‌فروشی مشتری $id");db()->commit();break;
            case '/account/address':
                sql('INSERT INTO customer_addresses(customer_id,title,recipient,phone,address,postal_code) VALUES(?,?,?,?,?,?)',
                    [$id,field('title',80),$c['full_name'],$c['phone'],field('address',1500),field('postal',20,false)]);break;
            case '/account/ticket':
                $kind=field('kind',40);
                if(!in_array($kind,['پشتیبانی','مرجوعی','استعلام قیمت'],true)) fail();
                sql('INSERT INTO tickets(customer_id,kind,message) VALUES(?,?,?)',[$id,$kind,field('message',2000)]);
                notice(null,"$kind • مشتری $id");break;
            case '/account/watch':
                $pid=num('id',1);
                if(post_text('remove')) sql('DELETE FROM watches WHERE product_id=? AND customer_id=?',[$pid,$id]);
                else sql('INSERT INTO watches SELECT ?,id,retail_price,available FROM catalog WHERE id=? AND active AND price_text=\'\' ON CONFLICT DO NOTHING',[$id,$pid]);
                break;
            case '/account/repeat':
                $order=val('SELECT items FROM orders WHERE id=? AND customer_id=?',[num('id',1),$id]);
                if(!$order) fail('سفارش یافت نشد.',404);
                $cart=[];
                foreach(json_decode($order,true) as $l){
                    if(!val("SELECT id FROM catalog WHERE id=? AND active AND price_text=''",[$l['id']]))
                        fail('این سفارش شامل کالای غیرفعال یا نیازمند استعلام است.',409);
                    $cart[$l['id']]=$l['qty'];
                }
                cart_save($cart);go('/cart');
            case '/account/import':
                if($c['wholesale_status']!=='approved') fail('فقط مشتری عمده',403);
                $f=$_FILES['file']??[];
                $cart=[];
                foreach(import_rows($f) as $r){
                    $sku=trim(str_replace("\xEF\xBB\xBF",'',$r[0]??''));
                    if(strtolower($sku)==='sku' && strtolower(trim($r[1]??''))==='qty') continue;
                    if(count($cart)>=100) fail('حداکثر ۱۰۰ ردیف مجاز است.');
                    $p=row('SELECT id,available FROM catalog WHERE sku=? AND active AND price_text=\'\'',[$sku]);
                    if(!$p || !preg_match('/^[1-9][0-9]{0,4}$/D',$r[1]??'') || isset($cart[$p['id']]) || $r[1]>$p['available']) fail('شناسه تکراری یا ناشناخته است، کالا نیاز به استعلام دارد یا تعداد نامعتبر است.');
                    $cart[$p['id']]=(int)$r[1];
                }
                if(!$cart) fail();
                cart_save($cart);go('/cart');
            default:fail('مسیر نامعتبر',404);
        }
        go('/account');
    }
    if(!$c){
        $phone=input('phone','موبایل ۰۹…','','tel');
        $fields=$phone.input('password','گذرواژه','','password');
        $otp=service_ready('sms')?form('/account/otp',$phone,'ارسال کد ورود'):'';
        page('ورود و ثبت‌نام','<div class="grid">'.card('ورود',form('/account/login',$fields,'ورود').$otp).
            card('ساخت حساب',form('/account/register',input('name','نام و نام خانوادگی').$fields.'<small>حداقل ۱۰ نویسه • حداکثر ۷۲ بایت</small>','ثبت‌نام')).'</div>');
    }
    $id=$c['id'];
    $status=['approved'=>'تأیید شده','pending'=>'در حال بررسی','rejected'=>'رد شده','not_requested'=>'ثبت نشده'];
    $body=card($c['full_name'],'کیف پول '.number_format($c['wallet']).' • بدهی '.number_format($c['debt']).' • سقف اعتبار '.number_format($c['credit_limit']).' ریال • امتیاز '.$c['points'].
        form('/account/logout','','خروج'));
    $body.=report('اعلان‌ها',['پیام','زمان'],sql('SELECT message,created_at::timestamp(0) FROM notices WHERE customer_id=? ORDER BY id DESC LIMIT 20',[$id]));
    $body.=card('خرید عمده • '.$status[$c['wholesale_status']],$c['wholesale_status']==='approved'?
        form('/account/import',input('file','فایل XLSX یا CSV اکسل با دو ستون sku,qty','','file'),'جایگزینی سبد از فایل'):
        form('/account/wholesale',input('business','نام شرکت یا مرکز').input('registration','شناسه ثبت').input('file','مدرک JPG یا PDF تا دو مگابایت','','file',''),'درخواست بررسی'));
    $orders='';
    foreach(sql('SELECT o.*, (SELECT tracking_code FROM shipping_events WHERE order_id=o.id ORDER BY id DESC LIMIT 1) AS tracking FROM orders o WHERE customer_id=? ORDER BY id DESC LIMIT 100',[$id]) as $o){
        $orders.='<article><a href="/invoice?id='.$o['id'].'">فاکتور شماره '.$o['id'].'</a> • '.STATES[$o['status']].' • '.number_format($o['total']).' ریال • رهگیری '.e($o['tracking']??'').
            form('/account/repeat','','جایگزینی سبد با این سفارش',$o['id']).'</article>';
    }
    $body.=card('سفارش‌ها',$orders?:'هنوز سفارشی ندارید.');
    $watch='';
    foreach(sql('SELECT p.*,w.price,w.stock AS old_stock FROM watches w JOIN catalog p ON p.id=w.product_id WHERE w.customer_id=? AND p.active',[$id]) as $p)
        $watch.='<a href="/product?id='.$p['id'].'">'.e($p['name']).'</a>'.($p['price_text']!==''?' • '.e($p['price_text']):($p['retail_price']<$p['price']?' • افت قیمت':'')).(!$p['old_stock'] && $p['available']?' • دوباره موجود شد':'').
            form('/account/watch',input('remove','',1,'hidden'),'حذف از علاقه‌مندی‌ها',$p['id']);
    $body.=card('علاقه‌مندی‌ها و هشدار قیمت',$watch?:'در صفحه محصول، پیگیری را فعال کنید.');
    $body.=report('نشانی‌ها',['عنوان','نشانی','کد پستی'],sql('SELECT title,address,postal_code FROM customer_addresses WHERE customer_id=?',[$id])).
        card('نشانی جدید',form('/account/address',input('title','عنوان').input('address','نشانی').input('postal','کد پستی','','text',''),'افزودن'));
    $body.=report('پیگیری درخواست‌ها',['نوع','متن','پاسخ'],sql('SELECT kind,message,reply FROM tickets WHERE customer_id=? ORDER BY id DESC',[$id])).
        card('ارتباط با فروشگاه',form('/account/ticket',select_box('kind',['پشتیبانی'=>'پشتیبانی','مرجوعی'=>'مرجوعی','استعلام قیمت'=>'استعلام قیمت']).'<textarea name="message" required placeholder="متن درخواست و شماره سفارش یا نام محصول"></textarea>','ارسال'));
    $body.=report('دستگاه‌ها',['مرورگر','آخرین فعالیت'],sql("SELECT agent,seen FROM devices WHERE customer_id=? AND seen>now()-interval '12 hours'",[$id])).
        form('/account/logout',input('all','',1,'hidden'),'خروج از همه دستگاه‌ها');
    page('حساب من',$body);
}
