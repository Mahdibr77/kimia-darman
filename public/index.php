<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
// Probe the web server and schema without creating sessions or running migrations.
if (($_SERVER['REQUEST_URI'] ?? '') === '/healthz') {
  try {
    header('X-Robots-Tag: noindex, nofollow');
    connect_db()->query('SELECT id FROM products LIMIT 0');
    echo 'ready';
  } catch (Throwable $error) {
    http_response_code(503);
  }
  exit;
}
ini_set('session.use_strict_mode','1');
ini_set('session.cookie_httponly','1');
ini_set('session.cookie_samesite','Strict');
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ini_set('session.cookie_secure','1');
// Do not replace an existing Strict session cookie during a cross-site payment return.
if(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)!=='/payment-return') session_start();
else $_SESSION=[];
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
$db = db();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if($method==='HEAD') $method='GET';
if(!in_array($path,['/','/articles','/product','/image'],true) && !str_starts_with($path,'/category/') && !str_starts_with($path,'/sitemap'))
    header('X-Robots-Tag: noindex, nofollow');
if (!isset($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function social_settings(): array {
  $defaults = ['instagram'=>'','whatsapp'=>'','telegram'=>'','eitaa'=>'','rubika'=>'','bale'=>''];
  $rows = db()->query('SELECT setting_key, setting_value FROM site_settings WHERE setting_key LIKE \'social_%\'')->fetchAll();
  foreach ($rows as $row) {
    $key = substr((string)$row['setting_key'], 7);
    if (array_key_exists($key, $defaults)) $defaults[$key] = (string)$row['setting_value'];
  }
  return $defaults;
}
function social_links(): string {
  $settings = social_settings();
  $items = [
    'اینستاگرام' => $settings['instagram'],
    'واتساپ' => $settings['whatsapp'],
    'تلگرام' => $settings['telegram'],
    'ایتا' => $settings['eitaa'],
    'روبیکا' => $settings['rubika'],
    'بله' => $settings['bale'],
  ];
  $html = '<nav class="social" aria-label="شبکه‌های اجتماعی و پشتیبانی">';
  foreach ($items as $label => $url) {
    if ($url === '' || !preg_match('~^https://~i', $url)) continue;
    $html .= '<a rel="noopener noreferrer" target="_blank" href="'.e($url).'">'.e($label).'</a>';
  }
  return $html.'</nav>';
}
function page(string $title, string $body): never {
  show_page($title,$body);
}
function csrf(): string { return '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">'; }
function post_text(string $key): string {
  $value = $_POST[$key] ?? '';
  return is_string($value) && !str_contains($value, "\0") && preg_match('//u', $value) ? $value : '';
}
function check_csrf(): void {
  if (!hash_equals($_SESSION['csrf'], post_text('csrf'))) {
    http_response_code(403);
    page('درخواست نامعتبر','<p>صفحه را تازه‌سازی کنید.</p>');
  }
}
function display_fields(array $p=[]): string {
    $text=$p['price_text']??'';
    return '<fieldset class="price-editor"><legend>نمایش زیر نام محصول</legend><label>نوع نمایش'.
        select_box('price_mode',['price'=>'قیمت عددی','text'=>'متن دلخواه'],$text===''?'price':'text').'</label>'.
        '<div data-amounts>'.input('retail','قیمت خرده (ریال)',$p['retail_price']??'','number','min="0" max="1000000000000"').
        input('wholesale','قیمت عمده (ریال)',$p['wholesale_price']??0,'number','min="0" max="1000000000000"').'</div>'.
        '<div data-caption>'.input('price_text','متن جایگزین قیمت',$text,'text','maxlength="60" placeholder="مثلاً تماس بگیرید"').
        '<small>تا وقتی این متن نمایش داده می‌شود، خرید مستقیم و نمایش قیمت خرده و عمده غیرفعال است.</small></div></fieldset>'.
        input('file','تصویر محصول (اختیاری، حداکثر ۲ مگابایت)','','file','accept="image/png,image/jpeg,image/webp"');
}

function price_caption(): string {
    $mode=$_POST['price_mode']??'price';
    if($mode==='price') return '';
    if($mode!=='text') fail();
    $text=field('price_text',60,false);
    if(!preg_match('/[^\\s\\p{Z}\\p{C}]/u',$text)) fail('متن جایگزین قیمت را وارد کنید.');
    return $text;
}

function optional_product_photo(int $id): void {
    if(($_FILES['file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) store_document('image',$id);
}

require __DIR__.'/../app/routes.php';
if ($path==='/admin') { header('Location: /management', true, 302); exit; }
if ($path==='/management/setup' && $method==='GET') {
 $count=(int)$db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
 if($count>0){header('Location: /management/login');exit;}
 $body='<section class="card" style="max-width:520px;margin:35px auto"><h2>راه‌اندازی اولیه مدیر اصلی</h2><p>این مرحله فقط یک‌بار انجام می‌شود. کلید راه‌اندازی را از خروجی نصب سرور وارد کنید.</p><form method="post" action="/management/setup">'.csrf().'<label>کلید راه‌اندازی</label><input name="setup_token" type="password" autocomplete="off" required><label>نام کاربری مدیر اصلی</label><input name="username" required minlength="4" maxlength="80" pattern="[A-Za-z0-9._\-]+"><label>گذرواژه مدیر اصلی</label><input id="admin-password" name="password" type="password" required minlength="14" autocomplete="new-password"><button type="button" onclick="const a=new Uint8Array(24);crypto.getRandomValues(a);document.getElementById(\'admin-password\').value=Array.from(a,x=>x.toString(16).padStart(2,\'0\')).join(\'\');document.getElementById(\'admin-password\').type=\'text\';">تولید خودکار رمز قوی</button><p><small>رمز حداقل ۱۴ نویسه و حداکثر ۷۲ بایت باشد.  پس از تولید، آن را در مدیر رمزعبور امن ذخیره کنید.</small></p><button type="submit">ساخت مدیر اصلی و قفل‌کردن ثبت‌نام اولیه</button></form></section>';
 page('راه‌اندازی مدیر اصلی',$body);
}
if ($path==='/management/setup' && $method==='POST') {
 check_csrf();
 $count=(int)$db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
 $token=post_text('setup_token');$expected=(string)(getenv('ADMIN_SETUP_TOKEN')?:'');
 $username=trim(post_text('username')); $password=post_text('password');
 if($count>0 || $expected==='' || $expected==='REPLACE_WITH_A_LONG_RANDOM_ONE_TIME_SETUP_KEY' || !hash_equals($expected,$token)) {http_response_code(403);page('راه‌اندازی مجاز نیست','<section class="card">کلید راه‌اندازی نامعتبر است یا مدیر قبلاً ساخته شده است.</section>');}
 // PHP 8.3 uses bcrypt. Count Unicode characters for the minimum and bytes for its input limit.
 if (!preg_match('/^[A-Za-z0-9._-]{4,80}$/D', $username)
     || strlen($password) > 72 || !preg_match('/\A.{14,}\z/us', $password)) {
   http_response_code(422);
   page('اطلاعات نامعتبر','<section class="card">نام کاربری باید ۴ تا ۸۰ نویسه شامل حروف انگلیسی، عدد، نقطه، خط تیره یا زیرخط باشد. رمز عبور باید حداقل ۱۴ نویسه و حداکثر ۷۲ بایت باشد.</section>');
 }
 $db->beginTransaction();
 try{
   $db->query("SELECT pg_advisory_xact_lock(734821)");
   if((int)$db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn()>0) throw new RuntimeException('مدیر قبلاً ایجاد شده است.');
   $q=$db->prepare("INSERT INTO admin_users(username,password_hash,role) VALUES(?,?,'superadmin') RETURNING id");
   $q->execute([$username,password_hash($password,PASSWORD_DEFAULT)]);
   $id=(int)$q->fetchColumn();
   $log=$db->prepare('INSERT INTO admin_audit_log(admin_id,action,detail) VALUES(?,?,?)');$log->execute([$id,'initial_setup','ساخت مدیر اصلی']);
   $db->commit();
 }catch(Throwable $e){$db->rollBack();http_response_code(409);page('راه‌اندازی انجام نشد','<section class="card">مدیر اصلی ساخته نشد؛ وضعیت را بررسی کنید.</section>');}
 session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['admin_id']=$id;$_SESSION['admin_role']='superadmin';register_device('admin',$id);
 page('مدیر اصلی ساخته شد','<section class="card"><h2>راه‌اندازی با موفقیت انجام شد</h2><p>اکنون حساب مدیر اصلی فعال است. کلید راه‌اندازی دیگر قابل استفاده نیست.</p><a class="btn" href="/management">ورود به مدیریت</a></section>');
}
if ($path==='/management/login' && $method==='GET') {
 $body='<section class="card" style="max-width:440px;margin:40px auto"><h2>ورود امن مدیریت</h2><p><small>این بخش فقط برای مدیران مجاز است.</small></p><form method="post" action="/management/login">'.csrf().'<label>نام کاربری</label><input name="username" autocomplete="username" required maxlength="80"><label>گذرواژه</label><input name="password" type="password" autocomplete="current-password" required><button>ورود به مدیریت</button></form></section>';
 page('ورود مدیریت',$body);
}
if ($path==='/management/login' && $method==='POST') {
 check_csrf();
 $username=field('username',80);
 throttle('admin:'.strtolower($username),12); $password=post_text('password');
 $q=$db->prepare('SELECT id,password_hash,role,is_active FROM admin_users WHERE username=? LIMIT 1');$q->execute([$username]);$admin=$q->fetch();
 if($admin && $admin['is_active'] && password_verify($password,(string)$admin['password_hash'])){
   admin_second_factor($admin);
   sql('DELETE FROM attempts WHERE bucket=?',[hash('sha256','admin:'.strtolower($username))]);
   register_device('admin',(int)$admin['id']);$_SESSION['admin']=true;$_SESSION['admin_id']=(int)$admin['id'];$_SESSION['admin_role']=$admin['role'];
   $log=$db->prepare('INSERT INTO admin_audit_log(admin_id,action,detail) VALUES(?,?,?)');$log->execute([(int)$admin['id'],'login','ورود موفق']);
   header('Location: /management');exit;
 }
 audit('failed_login','ورود ناموفق');
 notice(null,'ورود ناموفق به مدیریت');
 usleep(350000);
 http_response_code(401);
 page('ورود ناموفق','<section class="card">نام کاربری یا گذرواژه صحیح نیست.</section><p><a href="/management/login">تلاش دوباره</a></p>');
}
if ($path==='/management' && $method==='GET' && (($_SESSION['admin']??false)!==true)) { $count=(int)$db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn(); header('Location: '.($count===0?'/management/setup':'/management/login')); exit; }
if ($path==='/management' && $method==='GET' && (($_SESSION['admin']??false)===true)) {
   $stats=$db->query("SELECT (SELECT COUNT(*) FROM products) AS products,(SELECT COUNT(*) FROM products WHERE active=true) AS active_products,(SELECT COUNT(*) FROM orders) AS orders,(SELECT COUNT(*) FROM orders WHERE status='pending') AS pending_orders,(SELECT COALESCE(SUM(total),0) FROM orders WHERE payment_status='paid') AS paid_total")->fetch();
   $body='<section class="grid">';
   foreach(['کل محصولات'=>$stats['products'],'محصولات فعال'=>$stats['active_products'],'کل سفارش‌ها'=>$stats['orders'],'سفارش‌های در انتظار'=>$stats['pending_orders'],'مجموع پرداخت تأییدشده (ریال)'=>number_format((int)$stats['paid_total'])] as $label=>$value){$body.='<div class="card"><small>'.e($label).'</small><h2>'.e((string)$value).'</h2></div>';}
   $body.='</section>';
   $categories=$db->query('SELECT id,name FROM categories WHERE active=true ORDER BY sort_order,name')->fetchAll();
   $body.='<section class="card"><h2>افزودن محصول</h2><form method="post" action="/admin/product" enctype="multipart/form-data">'.csrf().'<input name="name" required maxlength="240" placeholder="نام محصول"><input name="sku" maxlength="80" placeholder="SKU (اختیاری)"><select name="category_id"><option value="">بدون دسته‌بندی</option>'.implode('',array_map(fn($c)=>'<option value="'.(int)$c['id'].'">'.e($c['name']).'</option>',$categories)).'</select><input name="category" maxlength="160" placeholder="عنوان دسته‌بندی نمایشی (اختیاری)"><input name="unit" maxlength="80" placeholder="واحد"><input name="stock" type="number" min="0" value="0" required placeholder="موجودی">'.display_fields().'<textarea name="description" placeholder="توضیحات محصول"></textarea><button>ثبت محصول</button></form></section>';
   $categories=$db->query('SELECT c.id,c.name,c.slug,p.name AS parent_name FROM categories c LEFT JOIN categories p ON p.id=c.parent_id ORDER BY c.sort_order,c.name')->fetchAll();
   $body.='<section class="card"><h2>دسته‌بندی‌ها</h2><form method="post" action="/admin/category">'.csrf().'<input name="name" required maxlength="180" placeholder="نام دسته‌بندی"><input name="slug" required maxlength="200" placeholder="شناسه انگلیسی یکتا (slug)"><select name="parent_id"><option value="">بدون والد (دسته اصلی)</option>';
   foreach($categories as $c){$body.='<option value="'.(int)$c['id'].'">'.e($c['name']).'</option>';}
   $body.='</select><button>افزودن دسته‌بندی</button></form><ul>';
   foreach($categories as $c){$body.='<li>'.e($c['name']).' — '.e((string)$c['slug']).($c['parent_name']?' (زیرمجموعه '.e($c['parent_name']).')':'').'</li>';}
   $body.='</ul></section>';
   $productPage=listing_page();
   $products=sql('SELECT id,name,sku,stock,retail_price,wholesale_price,price_text,active FROM products ORDER BY id DESC LIMIT 101 OFFSET ?', [($productPage-1)*100])->fetchAll();
   $pages=pagination('/management',$productPage,count($products)>100);
   $products=array_slice($products,0,100);
   $body.='<section class="card"><h2>مدیریت محصولات و موجودی</h2><p><small>برای تغییر اطلاعات، فرم ویرایش را باز کنید. غیرفعال‌سازی به‌جای حذف دائمی انجام می‌شود تا سوابق سفارش حفظ شود.</small></p>';
   foreach($products as $p){
     $body.='<details class="card"><summary>'.e($p['name']).' — موجودی '.(int)$p['stock'].' — '.($p['active']?'فعال':'غیرفعال').'</summary><form method="post" action="/admin/product-update" enctype="multipart/form-data">'.csrf().'<input type="hidden" name="id" value="'.(int)$p['id'].'"><input name="name" required value="'.e($p['name']).'" placeholder="نام"><input name="sku" value="'.e((string)$p['sku']).'" placeholder="SKU"><input readonly title="تغییر از بخش گردش موجودی" name="stock" type="number" min="0" required value="'.(int)$p['stock'].'">'.display_fields($p).'<button>ذخیره تغییرات</button></form><form method="post" action="/admin/product-toggle">'.csrf().'<input type="hidden" name="id" value="'.(int)$p['id'].'"><input type="hidden" name="active" value="'.($p['active']?'0':'1').'"><button>'.($p['active']?'غیرفعال‌کردن':'فعال‌کردن').'</button></form></details>';
   }
   $body.=$pages.'</section>';
   $body.='<section class="card"><h2>گردش موجودی</h2><p><small>هر اصلاح موجودی به‌صورت تراکنشی ثبت می‌شود و سابقه آن قابل پیگیری است.</small></p>';
   foreach($products as $p){$body.='<details><summary>'.e($p['name']).' — موجودی فعلی: '.(int)$p['stock'].'</summary><form method="post" action="/admin/stock-adjust">'.csrf().'<input type="hidden" name="product_id" value="'.(int)$p['id'].'"><input type="number" name="delta" required placeholder="تغییر موجودی؛ مثبت یا منفی"><select name="reason"><option value="purchase">ورود خرید</option><option value="return">مرجوعی</option><option value="correction">اصلاح موجودی</option></select><input name="note" maxlength="500" placeholder="توضیح یا شماره سند"><button>ثبت گردش موجودی</button></form></details>';}
   $body.='</section>';
   $customers=$db->query("SELECT id,full_name,phone,customer_type,wholesale_status,business_name,created_at FROM customers ORDER BY id DESC LIMIT 100")->fetchAll();
   $body.='<section class="card"><h2>مدیریت مشتریان و درخواست عمده‌فروشی</h2>';
   foreach($customers as $c){$body.='<details><summary>'.'#'.$c['id'].' '.e($c['full_name']).' — '.e($c['phone']).' — '.e($c['wholesale_status']).'</summary><p>'.e((string)$c['business_name']).'</p>'.(($_SESSION['admin_role']==='superadmin' && val("SELECT 1 FROM files WHERE kind='document' AND owner_id=?",[$c['id']]))?'<a href="/manage/document?id='.$c['id'].'">مدرک</a>':'').'<form method="post" action="/admin/customer-wholesale">'.csrf().'<input type="hidden" name="id" value="'.(int)$c['id'].'"><select name="decision"><option value="approved">تأیید مشتری عمده</option><option value="pending">در انتظار بررسی</option><option value="rejected">رد درخواست</option></select><button>ثبت تصمیم</button></form></details>';}
   if(!$customers)$body.='<p>هنوز مشتری ثبت‌شده‌ای در دفتر مشتریان وجود ندارد.</p>';
   $body.='</section>';
   $orders=$db->query('SELECT id,customer_name,phone,customer_type,shipping_method,total,status,payment_status,created_at FROM orders ORDER BY id DESC LIMIT 100')->fetchAll();
   $statuses=['pending'=>'در انتظار','confirmed'=>'تأیید شده','processing'=>'در حال آماده‌سازی','shipped'=>'ارسال شده','completed'=>'تکمیل شده','cancelled'=>'لغو شده'];
   $body.='<section class="card"><h2>مدیریت سفارش‌ها</h2>';
   foreach($orders as $o){
     $body.='<details class="card"><summary>سفارش #'.(int)$o['id'].' — '.e($o['customer_name']).' — '.number_format((int)$o['total']).' ریال</summary><p>تماس: '.e($o['phone']).' | نوع: '.($o['customer_type']==='wholesale'?'عمده':'خرده').' | پرداخت: '.e($o['payment_status']).' | ارسال: '.e($o['shipping_method']).'</p><form method="post" action="/admin/order-status">'.csrf().'<input type="hidden" name="id" value="'.(int)$o['id'].'"><select name="status">';
     foreach($statuses as $key=>$label){$selected=$o['status']===$key?' selected':'';$body.='<option value="'.e($key).'"'.$selected.'>'.e($label).'</option>';}
     $body.='</select><button>به‌روزرسانی وضعیت</button></form></details>';
   }
   if(!$orders)$body.='<p>هنوز سفارشی ثبت نشده است.</p>';
   $body.='</section>';
   $social=social_settings();
   $body.='<section class="card"><h2>تنظیمات شبکه‌های اجتماعی و پشتیبانی</h2><p><small>لینک‌ها را وارد کنید؛ فقط آدرس‌های HTTPS پذیرفته می‌شوند.</small></p><form method="post" action="/admin/social-settings">'.csrf();
   foreach(['instagram'=>'اینستاگرام','whatsapp'=>'واتساپ','telegram'=>'تلگرام','eitaa'=>'ایتا','rubika'=>'روبیکا','bale'=>'بله'] as $key=>$label){$body.='<label>'.e($label).'</label><input type="url" name="'.e($key).'" value="'.e($social[$key]).'" placeholder="https://...">';}
   $body.='<button>ذخیره تنظیمات ارتباطی</button></form></section><section class="card"><a href="/admin/logout">خروج از مدیریت</a></section>';
 panel('پنل مدیریت',$body);
}
if ($path==='/admin/login') { header('Location: /management/login', true, 302); exit; }
if ($path==='/admin/logout' || $path==='/management/logout') { if(isset($_SESSION['admin_id'])){$log=$db->prepare('INSERT INTO admin_audit_log(admin_id,action,detail) VALUES(?,?,?)');$log->execute([(int)$_SESSION['admin_id'],'logout','خروج']);} logout_devices(); if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);} session_destroy();header('Location: /management/login');exit;}
if ($path==='/admin/category' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 $name=trim((string)($_POST['name']??''));$slug=strtolower(trim((string)($_POST['slug']??'')));$parent=($_POST['parent_id']??'')!==''?(int)$_POST['parent_id']:null;
 if($name===''||!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$slug)) page('اطلاعات نامعتبر','<p>نام و شناسه انگلیسی معتبر لازم است.</p>');
 $q=$db->prepare('INSERT INTO categories(parent_id,name,slug) VALUES(?,?,?)');$q->execute([$parent,$name,$slug]);header('Location: /admin');exit;
}
if ($path==='/admin/stock-adjust' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 $id=(int)($_POST['product_id']??0);$delta=(int)($_POST['delta']??0);$reason=(string)($_POST['reason']??'correction');$note=trim((string)($_POST['note']??''));
 if($id<1||$delta===0||abs($delta)>1000000||!in_array($reason,['purchase','return','correction'],true)) page('اطلاعات نامعتبر','<p>مقدار گردش موجودی یا نوع عملیات معتبر نیست.</p>');
 $db->beginTransaction();
 $stock=val('SELECT stock FROM products WHERE id=? FOR UPDATE',[$id]);
 $tracked=val('SELECT COALESCE(SUM(quantity),0) FROM lots WHERE product_id=?',[$id]);
 if($stock===false || $stock+$delta<$tracked) fail('برای تغییر بچ از بخش انبار استفاده کنید.',409);
 move_stock($id,$delta,$reason,'manual',$note);
 $db->commit();
 header('Location: /admin');exit;
}
if ($path==='/admin/customer-wholesale' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 $decision=(string)($_POST['decision']??'pending');if(!in_array($decision,['approved','pending','rejected'],true))page('وضعیت نامعتبر','');
 $type=$decision==='approved'?'wholesale':'retail';$q=$db->prepare('UPDATE customers SET wholesale_status=?,customer_type=?,updated_at=NOW() WHERE id=?');$q->execute([$decision,$type,(int)($_POST['id']??0)]);header('Location: /admin');exit;
}
if ($path==='/admin/product-update' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 $id=num('id',1);
 $name=field('name',240);
 $sku=field('sku',80,false);
 $caption=price_caption();
 $db->beginTransaction();
 if($caption!==''){
    $changed=sql('UPDATE products SET name=?,sku=?,price_text=?,updated_at=now() WHERE id=?',[$name,$sku!==''?$sku:null,$caption,$id]);
 }else{
    $retail=num('retail',1);
    $wholesale=num('wholesale',0,1000000000000,0);
    $changed=sql("UPDATE products SET name=?,sku=?,price_text='',retail_price=?,wholesale_price=?,updated_at=now()
        WHERE id=? AND ?::bigint>=ceil(cost::numeric*(100+floor_pct)/100)",[$name,$sku!==''?$sku:null,$retail,$wholesale,$id,$retail]);
 }
 if(!$changed->rowCount()) fail('قیمت کمتر از کف مجاز است یا محصول پیدا نشد.');
 optional_product_photo($id);
 $db->commit();
 go('/admin');
}
if ($path==='/admin/product-toggle' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 $q=$db->prepare('UPDATE products SET active=?,updated_at=NOW() WHERE id=?');
 $q->bindValue(1, post_text('active')==='1', PDO::PARAM_BOOL);
 $q->bindValue(2, (int)post_text('id'), PDO::PARAM_INT);
 $q->execute();
 header('Location: /admin');exit;
}
if ($path==='/admin/order-status' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 order_state(num('id',1),field('status'));go('/admin');
}
if ($path==='/admin/social-settings' && $method==='POST') {
 check_csrf();
 if (($_SESSION['admin']??false)!==true) { http_response_code(403); page('دسترسی غیرمجاز',''); }
 $allowed=['instagram','whatsapp','telegram','eitaa','rubika','bale'];
 $values = [];
 foreach($allowed as $key){
   $value=trim((string)($_POST[$key]??''));
   if($value!=='' && (strlen($value)>500 || !filter_var($value,FILTER_VALIDATE_URL) || strtolower((string)parse_url($value,PHP_URL_SCHEME))!=='https' || !parse_url($value,PHP_URL_HOST))){
     http_response_code(422); page('آدرس نامعتبر','<p>لینک هر شبکه باید یک آدرس معتبر HTTPS باشد.</p><p><a href="/admin">بازگشت به مدیریت</a></p>');
   }
   $values['social_'.$key] = $value;
 }
 $db->beginTransaction();
 $save=$db->prepare('INSERT INTO site_settings(setting_key,setting_value) VALUES(?,?) ON CONFLICT(setting_key) DO UPDATE SET setting_value=EXCLUDED.setting_value, updated_at=NOW()');
 foreach ($values as $key => $value) {
   $save->execute([$key, $value]);
 }
 $db->commit();
 header('Location: /admin'); exit;
}
if ($path==='/admin/product' && $method==='POST') {
 $db->beginTransaction();
 $caption=price_caption();
 $pid=val('INSERT INTO products(category_id,sku,name,description,category,unit,retail_price,wholesale_price,price_text) VALUES(?,?,?,?,?,?,?,?,?) RETURNING id',
    [num('category_id',0,1000000000,0)?:null,field('sku',80,false)?:null,field('name',240),field('description',12000,false),
     field('category',160,false),field('unit',80,false)?:'عدد',
     $caption===''?num('retail',1):0,$caption===''?num('wholesale',0,1000000000000,0):0,$caption]);
 optional_product_photo((int)$pid);
 if($stock=num('stock',0,1000000,0)) move_stock($pid,$stock,'opening','opening');
 $db->commit();go('/admin');
}
http_response_code(404); page('صفحه پیدا نشد','<p>مسیر درخواستی وجود ندارد.</p>');
