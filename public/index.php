<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
// Probe the web server and schema without creating sessions or running migrations.
if (($_SERVER['REQUEST_URI'] ?? '') === '/healthz') {
  try {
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
session_start();
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
$db = db();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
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
  echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).' | کیمیا درمان</title><style>
  body{font-family:Tahoma,Arial;background:#f5f7fa;color:#17212b;margin:0}header{background:#fff;border-bottom:1px solid #e3e8ee;padding:18px 5%;display:flex;justify-content:space-between;align-items:center}header b{font-size:22px;color:#c92735}main{max-width:1100px;margin:32px auto;padding:0 16px}.card{background:#fff;border:1px solid #e4e9ef;border-radius:14px;padding:20px;margin:12px 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}input,textarea,select{box-sizing:border-box;width:100%;padding:12px;border:1px solid #ccd5df;border-radius:8px;margin:6px 0 14px}button,.btn{background:#bd2635;color:white;border:0;border-radius:8px;padding:11px 18px;cursor:pointer;text-decoration:none;display:inline-block}small{color:#65717e}.price{font-weight:bold;font-size:18px;color:#bd2635}footer{text-align:center;padding:35px;color:#697586}.social{display:flex;justify-content:center;gap:9px;flex-wrap:wrap;margin-top:14px}.social a{background:#fff;border:1px solid #dce3ea;border-radius:999px;padding:8px 13px;color:#344454;text-decoration:none;font-size:14px}.social a:hover{border-color:#bd2635;color:#bd2635}@media(max-width:600px){header{display:block}header nav{margin-top:12px}}
  </style><header><b>♥ کیمیا درمان</b><nav><a href="/">فروشگاه</a>　<a href="/cart">سبد خرید</a></nav></header><main><h1>'.e($title).'</h1>'.$body.'</main><footer>🏪 کیمیا درمان؛ ارائه خدمات به سراسر کشور　☎️ پشتیبانی ۲۴ ساعته'.social_links().'</footer></html>'; exit;
}
function csrf(): string { return '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">'; }
function post_text(string $key): string {
  $value = $_POST[$key] ?? '';
  return is_string($value) && !str_contains($value, "\0") && preg_match('//u', $value) ? $value : '';
}
function check_csrf(): void {
  if (!hash_equals($_SESSION['csrf'], post_text('csrf'))) {
    http_response_code(419);
    page('درخواست نامعتبر','<p>صفحه را تازه‌سازی کنید.</p>');
  }
}
if ($path === '/' && $method === 'GET') {
 $rows=$db->query('SELECT * FROM products WHERE active=true ORDER BY id DESC')->fetchAll();
 $body='<p>فروش عمده و خرده محصولات کیمیا درمان</p><div class="grid">';
 foreach($rows as $p){$body.='<section class="card"><h3>'.e($p['name']).'</h3><p>'.e($p['description']).'</p><small>'.e($p['category']).' · موجودی '.(int)$p['stock'].' '.e($p['unit']).'</small><p class="price">قیمت خرده: '.number_format((int)$p['retail_price']).' ریال</p><form method="post" action="/cart">'.csrf().'<input type="hidden" name="id" value="'.(int)$p['id'].'"><button>افزودن به سبد</button></form></section>';}
 $body.='</div>'; if(!$rows)$body.='<section class="card">کاتالوگ هنوز ثبت نشده است. محصولات بعداً از پنل مدیریت اضافه می‌شوند.</section>';
 page('فروشگاه کیمیا درمان',$body);
}
if ($path==='/cart' && $method==='POST') { check_csrf(); $_SESSION['cart'][(int)$_POST['id']]=($_SESSION['cart'][(int)$_POST['id']]??0)+1; header('Location: /cart'); exit; }
if ($path==='/cart' && $method==='GET') {
 $body='<form method="post" action="/checkout">'.csrf().'<div class="grid">';
 foreach(($_SESSION['cart']??[]) as $id=>$qty){$s=$db->prepare('SELECT name,retail_price FROM products WHERE id=? AND active=true');$s->execute([$id]);if($p=$s->fetch())$body.='<div class="card">'.e($p['name']).' × '.(int)$qty.'<p>'.number_format((int)$p['retail_price']*(int)$qty).' ریال</p></div>';}
 $body.='</div><h3>اطلاعات سفارش</h3><input name="name" required placeholder="نام و نام خانوادگی"><input name="phone" required placeholder="شماره تماس"><select name="type"><option value="retail">مصرف‌کننده</option><option value="wholesale">مشتری عمده (نیازمند تأیید مدیر)</option></select><select name="shipping"><option value="post">پست</option><option value="tipax">تیپاکس</option><option value="city_courier">پیک درون‌شهری</option></select><textarea name="address" required placeholder="نشانی کامل"></textarea><button>ثبت درخواست سفارش</button></form><p><small>درگاه پرداخت تا زمان اتصال پذیرنده رسمی فعال نیست؛ این فرم فقط درخواست سفارش ثبت می‌کند.</small></p>';
 page('سبد خرید',$body);
}
if ($path==='/checkout' && $method==='POST') {
 check_csrf(); $items=[];$total=0;
 foreach(($_SESSION['cart']??[]) as $id=>$qty){$s=$db->prepare('SELECT id,name,retail_price,stock FROM products WHERE id=? AND active=true');$s->execute([$id]);if($p=$s->fetch()){$q=min((int)$qty,(int)$p['stock']);if($q>0){$items[]=['id'=>(int)$id,'name'=>$p['name'],'qty'=>$q,'unit_price'=>(int)$p['retail_price']];$total+=(int)$p['retail_price']*$q;}}}
 if(!$items) page('سبد خالی است','<p>محصول موجودی برای سفارش نیست.</p>');
 $s=$db->prepare('INSERT INTO orders(customer_name,phone,customer_type,shipping_method,address,items,total) VALUES(?,?,?,?,?,?,?)');
 $s->execute([trim($_POST['name']),trim($_POST['phone']),$_POST['type']==='wholesale'?'wholesale':'retail',$_POST['shipping'],trim($_POST['address']),json_encode($items,JSON_UNESCAPED_UNICODE),$total]);
 unset($_SESSION['cart']); page('درخواست ثبت شد','<section class="card">درخواست سفارش ثبت شد. پرداخت آنلاین هنوز فعال نشده است؛ تیم فروش برای هماهنگی با شما تماس می‌گیرد.</section>');
}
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
 session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['admin_id']=$id;$_SESSION['admin_role']='superadmin';
 page('مدیر اصلی ساخته شد','<section class="card"><h2>راه‌اندازی با موفقیت انجام شد</h2><p>اکنون حساب مدیر اصلی فعال است. کلید راه‌اندازی دیگر قابل استفاده نیست.</p><a class="btn" href="/management">ورود به مدیریت</a></section>');
}
if ($path==='/management/login' && $method==='GET') {
 $body='<section class="card" style="max-width:440px;margin:40px auto"><h2>ورود امن مدیریت</h2><p><small>این بخش فقط برای مدیران مجاز است.</small></p><form method="post" action="/management/login">'.csrf().'<label>نام کاربری</label><input name="username" autocomplete="username" required maxlength="80"><label>گذرواژه</label><input name="password" type="password" autocomplete="current-password" required><button>ورود به مدیریت</button></form></section>';
 page('ورود مدیریت',$body);
}
if ($path==='/management/login' && $method==='POST') {
 check_csrf();
 $username=trim(post_text('username')); $password=post_text('password');
 $q=$db->prepare('SELECT id,password_hash,role,is_active FROM admin_users WHERE username=? LIMIT 1');$q->execute([$username]);$admin=$q->fetch();
 if($admin && $admin['is_active'] && password_verify($password,(string)$admin['password_hash'])){
   session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['admin_id']=(int)$admin['id'];$_SESSION['admin_role']=$admin['role'];
   $log=$db->prepare('INSERT INTO admin_audit_log(admin_id,action,detail) VALUES(?,?,?)');$log->execute([(int)$admin['id'],'login','ورود موفق']);
   header('Location: /management');exit;
 }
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
   $body.='<section class="card"><h2>افزودن محصول</h2><form method="post" action="/admin/product">'.csrf().'<input name="name" required maxlength="240" placeholder="نام محصول"><input name="sku" maxlength="80" placeholder="SKU (اختیاری)"><select name="category_id"><option value="">بدون دسته‌بندی</option>'.implode('',array_map(fn($c)=>'<option value="'.(int)$c['id'].'">'.e($c['name']).'</option>',$categories)).'</select><input name="category" maxlength="160" placeholder="عنوان دسته‌بندی نمایشی (اختیاری)"><input name="unit" maxlength="80" placeholder="واحد"><input name="stock" type="number" min="0" value="0" required placeholder="موجودی"><input name="retail" type="number" min="0" value="0" required placeholder="قیمت خرده (ریال)"><input name="wholesale" type="number" min="0" value="0" required placeholder="قیمت عمده (ریال)"><textarea name="description" placeholder="توضیحات محصول"></textarea><button>ثبت محصول</button></form></section>';
   $categories=$db->query('SELECT c.id,c.name,c.slug,p.name AS parent_name FROM categories c LEFT JOIN categories p ON p.id=c.parent_id ORDER BY c.sort_order,c.name')->fetchAll();
   $body.='<section class="card"><h2>دسته‌بندی‌ها</h2><form method="post" action="/admin/category">'.csrf().'<input name="name" required maxlength="180" placeholder="نام دسته‌بندی"><input name="slug" required maxlength="200" placeholder="شناسه انگلیسی یکتا (slug)"><select name="parent_id"><option value="">بدون والد (دسته اصلی)</option>';
   foreach($categories as $c){$body.='<option value="'.(int)$c['id'].'">'.e($c['name']).'</option>';}
   $body.='</select><button>افزودن دسته‌بندی</button></form><ul>';
   foreach($categories as $c){$body.='<li>'.e($c['name']).' — '.e((string)$c['slug']).($c['parent_name']?' (زیرمجموعه '.e($c['parent_name']).')':'').'</li>';}
   $body.='</ul></section>';
   $products=$db->query('SELECT id,name,sku,stock,retail_price,wholesale_price,active FROM products ORDER BY id DESC LIMIT 100')->fetchAll();
   $body.='<section class="card"><h2>مدیریت محصولات و موجودی</h2><p><small>برای تغییر اطلاعات، فرم ویرایش را باز کنید. غیرفعال‌سازی به‌جای حذف دائمی انجام می‌شود تا سوابق سفارش حفظ شود.</small></p>';
   foreach($products as $p){
     $body.='<details class="card"><summary>'.e($p['name']).' — موجودی '.(int)$p['stock'].' — '.($p['active']?'فعال':'غیرفعال').'</summary><form method="post" action="/admin/product-update">'.csrf().'<input type="hidden" name="id" value="'.(int)$p['id'].'"><input name="name" required value="'.e($p['name']).'" placeholder="نام"><input name="sku" value="'.e((string)$p['sku']).'" placeholder="SKU"><input name="stock" type="number" min="0" required value="'.(int)$p['stock'].'"><input name="retail" type="number" min="0" required value="'.(int)$p['retail_price'].'"><input name="wholesale" type="number" min="0" required value="'.(int)$p['wholesale_price'].'"><button>ذخیره تغییرات</button></form><form method="post" action="/admin/product-toggle">'.csrf().'<input type="hidden" name="id" value="'.(int)$p['id'].'"><input type="hidden" name="active" value="'.($p['active']?'0':'1').'"><button>'.($p['active']?'غیرفعال‌کردن':'فعال‌کردن').'</button></form></details>';
   }
   $body.='</section>';
   $body.='<section class="card"><h2>گردش موجودی</h2><p><small>هر اصلاح موجودی به‌صورت تراکنشی ثبت می‌شود و سابقه آن قابل پیگیری است.</small></p>';
   foreach($products as $p){$body.='<details><summary>'.e($p['name']).' — موجودی فعلی: '.(int)$p['stock'].'</summary><form method="post" action="/admin/stock-adjust">'.csrf().'<input type="hidden" name="product_id" value="'.(int)$p['id'].'"><input type="number" name="delta" required placeholder="تغییر موجودی؛ مثبت یا منفی"><select name="reason"><option value="purchase">ورود خرید</option><option value="return">مرجوعی</option><option value="correction">اصلاح موجودی</option></select><input name="note" maxlength="500" placeholder="توضیح یا شماره سند"><button>ثبت گردش موجودی</button></form></details>';}
   $body.='</section>';
   $customers=$db->query("SELECT id,full_name,phone,customer_type,wholesale_status,business_name,created_at FROM customers ORDER BY id DESC LIMIT 100")->fetchAll();
   $body.='<section class="card"><h2>مدیریت مشتریان و درخواست عمده‌فروشی</h2>';
   foreach($customers as $c){$body.='<details><summary>'.e($c['full_name']).' — '.e($c['phone']).' — '.e($c['wholesale_status']).'</summary><p>'.e((string)$c['business_name']).'</p><form method="post" action="/admin/customer-wholesale">'.csrf().'<input type="hidden" name="id" value="'.(int)$c['id'].'"><select name="decision"><option value="approved">تأیید مشتری عمده</option><option value="pending">در انتظار بررسی</option><option value="rejected">رد درخواست</option></select><button>ثبت تصمیم</button></form></details>';}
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
 page('پنل مدیریت',$body);
}
if ($path==='/admin/login') { header('Location: /management/login', true, 302); exit; }
if ($path==='/admin/logout' || $path==='/management/logout') { if(isset($_SESSION['admin_id'])){$log=$db->prepare('INSERT INTO admin_audit_log(admin_id,action,detail) VALUES(?,?,?)');$log->execute([(int)$_SESSION['admin_id'],'logout','خروج']);} $_SESSION=[]; if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);} session_destroy();header('Location: /management/login');exit;}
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
 try{$q=$db->prepare('UPDATE products SET stock=stock+?,updated_at=NOW() WHERE id=? AND stock+?>=0 RETURNING stock');$q->execute([$delta,$id,$delta]);if(!$q->fetch())throw new RuntimeException('موجودی نمی‌تواند منفی شود یا محصول وجود ندارد.');$q=$db->prepare('INSERT INTO stock_movements(product_id,quantity_delta,reason,note) VALUES(?,?,?,?)');$q->execute([$id,$delta,$reason,$note]);$db->commit();}catch(Throwable $e){$db->rollBack();page('خطا در اصلاح موجودی','<p>'.e($e->getMessage()).'</p>');}
 header('Location: /admin');exit;
}
if ($path==='/admin/customer-wholesale' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 $decision=(string)($_POST['decision']??'pending');if(!in_array($decision,['approved','pending','rejected'],true))page('وضعیت نامعتبر','');
 $type=$decision==='approved'?'wholesale':'retail';$q=$db->prepare('UPDATE customers SET wholesale_status=?,customer_type=?,updated_at=NOW() WHERE id=?');$q->execute([$decision,$type,(int)($_POST['id']??0)]);header('Location: /admin');exit;
}
if ($path==='/admin/product-update' && $method==='POST') {
 check_csrf(); if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}
 $id=max(0,(int)($_POST['id']??0));$name=trim((string)($_POST['name']??''));$sku=trim((string)($_POST['sku']??''));$stock=max(0,(int)($_POST['stock']??0));$retail=max(0,(int)($_POST['retail']??0));$wholesale=max(0,(int)($_POST['wholesale']??0));
 if($id<1||$name==='') page('اطلاعات نامعتبر','<p>نام و شناسه محصول الزامی است.</p>');
 $q=$db->prepare('UPDATE products SET name=?,sku=?,stock=?,retail_price=?,wholesale_price=?,updated_at=NOW() WHERE id=?');
 $q->execute([$name,$sku!==''?$sku:null,$stock,$retail,$wholesale,$id]);header('Location: /admin');exit;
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
 $allowed=['pending','confirmed','processing','shipped','completed','cancelled'];$status=(string)($_POST['status']??'pending');
 if(!in_array($status,$allowed,true)) page('وضعیت نامعتبر','<p>وضعیت سفارش معتبر نیست.</p>');
 $q=$db->prepare('UPDATE orders SET status=? WHERE id=?');$q->execute([$status,(int)($_POST['id']??0)]);header('Location: /admin');exit;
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
if ($path==='/admin/product' && $method==='POST') {check_csrf();if(($_SESSION['admin']??false)!==true){http_response_code(403);page('دسترسی غیرمجاز','');}$s=$db->prepare('INSERT INTO products(category_id,sku,name,description,category,unit,stock,retail_price,wholesale_price) VALUES(?,?,?,?,?,?,?,?,?)');$categoryId=($_POST['category_id']??'')!==''?(int)$_POST['category_id']:null;$s->execute([$categoryId,$_POST['sku']?:null,trim($_POST['name']),trim($_POST['description']),trim($_POST['category']),trim($_POST['unit'])?:'عدد',max(0,(int)$_POST['stock']),max(0,(int)$_POST['retail']),max(0,(int)$_POST['wholesale'])]);header('Location: /admin');exit;}
http_response_code(404); page('صفحه پیدا نشد','<p>مسیر درخواستی وجود ندارد.</p>');
