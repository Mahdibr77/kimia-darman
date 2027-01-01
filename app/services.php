<?php
declare(strict_types=1);
// Only operator-provisioned HTTPS adapters are allowed. No URLs from forms.
const SERVICES=['digikala'=>'دیجی‌کالا','torob'=>'ترب','basalam'=>'باسلام','post'=>'پست','tipax'=>'تیپاکس','sms'=>'پیامک','ai'=>'دستیار','payment_a'=>'درگاه یک','payment_b'=>'درگاه دو'];
function service_ready(string $name): bool {
    if(!isset(SERVICES[$name])) return false;
    $key='KIMIA_'.strtoupper($name);
    $url=(string)getenv($key.'_URL');
    return str_starts_with($url,'https://') && filter_var($url,FILTER_VALIDATE_URL) && getenv($key.'_KEY')!==false && getenv($key.'_KEY')!=='';
}
function adapter(string $name,array $payload): array {
    if(!service_ready($name)) throw new RuntimeException('Missing adapter configuration');
    $key='KIMIA_'.strtoupper($name);
    $options=['method'=>'POST','timeout'=>12,'follow_location'=>0,'max_redirects'=>0,'ignore_errors'=>true,
        'header'=>['Content-Type: application/json','Accept: application/json','Authorization: Bearer '.getenv($key.'_KEY')],
        'content'=>json_encode($payload,JSON_THROW_ON_ERROR)];
    $res=@file_get_contents(getenv($key.'_URL'),false,stream_context_create(['http'=>$options]),0,1000000);
    if(!$res || !preg_match('~^HTTP/\S+ 2\d\d ~',$http_response_header[0]??'')) throw new RuntimeException('Adapter unavailable');
    $data=json_decode($res,true,32,JSON_THROW_ON_ERROR);
    if(($data['ok']??false)!==true) throw new RuntimeException('Operation rejected');
    return $data;
}
function send_code(string $type,string $phone): void {
    throttle('code:'.$phone,3);
    $code=(string)random_int(100000,999999);
    unset($_SESSION[$type.'_otp']);
    try{adapter('sms',['action'=>'otp','phone'=>$phone,'code'=>$code]);}
    catch(Throwable){fail('سرویس پیامک در دسترس نیست.',503);}
    $_SESSION[$type.'_otp']=[$phone,password_hash($code,PASSWORD_DEFAULT),time()+120];
}
function verify_code(string $type,string $phone): bool {
    [$dest,$hash,$expiry]=$_SESSION[$type.'_otp']??['','',0];
    unset($_SESSION[$type.'_otp']);
    return $dest===$phone && time()<$expiry && password_verify(post_text('otp'),$hash);
}
function admin_second_factor(array $admin): void {
    $phone=getenv('KIMIA_ADMIN_SMS_'.$admin['id']);
    if(!$phone) return;
    if(post_text('otp')){
        if(!verify_code('admin',$phone)) fail('کد دوم نامعتبر است.',401);
        return;
    }
    send_code('admin',$phone);
    page('تأیید دومرحله‌ای',form('/management/login',input('username','نام کاربری',$admin['username']).input('password','گذرواژه','','password').input('otp','کد یک‌بارمصرف پیامک'),'تأیید ورود'));
}
function security_page(string $method): never {
    if($method==='POST'){
        $op=field('op');
        if($op==='create'){
            $role=field('role'); $username=field('username',80); $password=post_text('password');
            if(!in_array($role,['manager','sales','warehouse'],true)||!preg_match('/^[A-Za-z0-9._-]{4,80}$/D',$username)||
                strlen($password)>72 || !preg_match('/\A.{14,}\z/us',$password)) fail();
            sql('INSERT INTO admin_users(username,password_hash,role) VALUES(?,?,?)',[$username,password_hash($password,PASSWORD_DEFAULT),$role]);
        }elseif($op==='revoke') revoke_devices('admin',num('id',1));
        elseif($op==='toggle'){
            $id=num('id',1);
            sql("UPDATE admin_users SET is_active=NOT is_active WHERE id=? AND role<>'superadmin'",[$id]);
            revoke_devices('admin',$id);
        }else fail();
        go('/manage/security');
    }
    $s=card('تعریف مدیر',form('/manage/security',op('create').input('username','نام کاربری انگلیسی').input('password','گذرواژه حداقل ۱۴ نویسه','','password').
        select_box('role',['manager'=>'مدیر فروشگاه','sales'=>'فروش و ارسال','warehouse'=>'انباردار']),'ایجاد کاربر'));
    foreach(sql('SELECT id,username,role,is_active FROM admin_users ORDER BY id') as $a){
        $s.=card('#'.$a['id'].' '.$a['username'].' • '.$a['role'],(getenv('KIMIA_ADMIN_SMS_'.$a['id'])?'تأیید دومرحله‌ای تنظیم شده':'تأیید دومرحله‌ای تنظیم نشده').
            form('/manage/security',op('revoke'),'خروج از همه دستگاه‌ها',$a['id']).
            ($a['role']==='superadmin'?'':form('/manage/security',op('toggle'),$a['is_active']?'غیرفعال‌سازی':'فعال‌سازی',$a['id'])));
    }
    $s.=report('نشست مدیران',['مدیر','مرورگر','آخرین فعالیت'],sql("SELECT admin_id,agent,seen FROM devices WHERE admin_id IS NOT NULL AND seen>now()-interval '12 hours'"));
    $s.=report('گزارش ممیزی',['مدیر','رویداد','جزئیات','زمان'],sql('SELECT admin_id,action,detail,created_at FROM admin_audit_log ORDER BY id DESC LIMIT 200'));
    panel('امنیت و کارکنان',$s);
}
function content_page(string $method): never {
    if($method==='POST'){
        switch(post_text('op')){
            case 'appearance':
                save_setting('theme',post_text('theme')==='dark'?'dark':'light');
                save_setting('banner',field('banner',160));break;
            case 'article':
                sql('INSERT INTO articles(title,body) VALUES(?,?)',[field('title',180),field('body',30000)]);break;
            case 'delete':
                $id=num('id',1);
                db()->beginTransaction();
                sql('DELETE FROM articles WHERE id=?',[$id]);
                sql('DELETE FROM site_settings WHERE setting_key IN (?,?)',['article_title_'.$id,'article_desc_'.$id]);
                db()->commit();break;
            case 'seo':
                $id=num('id',1);db()->beginTransaction();
                if(!sql('UPDATE products SET seo_title=?,seo_description=? WHERE id=?',[field('title',150,false),field('description',500,false),$id])->rowCount()) fail();
                if(!empty($_FILES['file']['name'])) store_document('image',$id);
                db()->commit();break;
            default: fail();
        }
        go('/manage/content');
    }
    $s=card('ظاهر و جست‌وجو',form('/manage/content',op('appearance').input('banner','تیتر بنر',setting('banner','تأمین تجهیزات پزشکی برای مراکز درمانی')).
        select_box('theme',['light'=>'روشن','dark'=>'تاریک'],setting('theme')),'ذخیره'));
    $s.=card('مقاله جدید',form('/manage/content',op('article').input('title','عنوان').'<textarea name="body" required placeholder="متن مقاله"></textarea>','انتشار'));
    foreach(sql('SELECT id,title FROM articles ORDER BY id DESC') as $a) $s.=form('/manage/content',op('delete').e($a['title']).' ','حذف مطلب',$a['id']);
    foreach(sql('SELECT id,name,seo_title,seo_description FROM products ORDER BY id DESC') as $p)
        $s.='<details class="card"><summary>'.e($p['name']).'</summary>'.form('/manage/content',op('seo').input('title','عنوان سئو',$p['seo_title'],'text','').input('description','توضیحات سئو',$p['seo_description'],'text','').input('file','تصویر محصول تا ۲ مگابایت','','file','accept="image/png,image/jpeg,image/webp"'),'ذخیره',$p['id']).'</details>';
    panel('محتوا و ظاهر','<a href="/manage/seo">تنظیمات سئو و وضعیت اینماد</a>'.$s);
}
function services_page(string $method): never {
    if($method==='POST'){
        $op=field('op');
        if($op==='analysis'){
            if(!service_ready('ai')) fail('اتصال دستیار تنظیم نشده است.');
            $summary=[
                'action'=>'analysis','locale'=>'fa','currency'=>'IRR',
                'days'=>sql("SELECT created_at::date AS day,count(*) AS orders,sum(total) AS revenue,sum(total-goods_cost-shipping_cost) AS margin
                    FROM orders WHERE created_at>=CURRENT_DATE-30 AND payment_status='paid' AND status<>'cancelled' GROUP BY 1 ORDER BY 1")->fetchAll(),
                'products'=>sql("WITH sales AS (SELECT (item->>'id')::bigint AS pid,sum((item->>'qty')::int) AS sold FROM orders o
                    CROSS JOIN LATERAL jsonb_array_elements(o.items) item WHERE o.created_at>=CURRENT_DATE-30 AND payment_status='paid' AND status<>'cancelled' GROUP BY 1)
                    SELECT id,available,reorder_at,coalesce(sold,0) AS sold FROM catalog LEFT JOIN sales ON pid=id WHERE active ORDER BY available LIMIT 100")->fetchAll(),
                'failures'=>sql("SELECT kind,count(*) AS errors FROM jobs WHERE state='failed' AND created_at>=CURRENT_DATE-30 GROUP BY kind")->fetchAll()
            ];
            try{$answer=adapter('ai',$summary);}catch(Throwable){fail('پاسخ دستیار دریافت نشد.',503);}
            if(!is_string($answer['text']??null) || strlen($answer['text'])>20000) fail('پاسخ نامعتبر است.',502);
            save_setting('ai_analysis',date('Y-m-d H:i').' • '.$answer['text']);
        }elseif($op==='draft'){
            $id=num('id',1);$p=row('SELECT name,category,unit,description FROM products WHERE id=?',[$id]);
            if(!$p || !service_ready('ai')) fail('اتصال دستیار تنظیم نشده است.');
            try{$res=adapter('ai',['action'=>'draft','product'=>$p,'locale'=>'fa']);}catch(Throwable){fail('پاسخ دستیار دریافت نشد.',503);}
            if(!is_string($res['text']??null) || strlen($res['text'])>12000) fail();
            sql('INSERT INTO drafts(product_id,body,title,description) VALUES(?,?,?,?)',[$id,$res['text'],(string)($res['title']??''),(string)($res['description']??'')]);
        }elseif($op==='approve'){
            db()->beginTransaction();
            $pid=val('DELETE FROM drafts WHERE id=? RETURNING product_id',[num('id',1)]);
            if(!$pid) fail();
            sql("UPDATE products SET description=?,seo_title=COALESCE(NULLIF(?,''),seo_title),seo_description=COALESCE(NULLIF(?,''),seo_description) WHERE id=?",
                [field('text',12000),field('title',150,false),field('summary',500,false),$pid]);
            db()->commit();
        }elseif($op==='sync'){
            $name=field('provider');
            if(!in_array($name,['digikala','torob','basalam'],true)||!service_ready($name)) fail();
            save_setting('sync_'.$name,(string)num('minutes',0,1440));
            sql('INSERT INTO jobs(kind) VALUES(?)',['sync_'.$name]);
        }else fail();
        go('/manage/services');
    }
    $s='<p>اتصال از طریق رابط اختصاصی HTTPS سرور انجام می‌شود. وجود تنظیمات، موفقیت اتصال را تأیید نمی‌کند.</p>';
    foreach(SERVICES as $name=>$label){
        $active=service_ready($name);
        $detail=$active?'رابط پیکربندی شده':'تنظیم نشده';
        if($active && in_array($name,['digikala','torob','basalam'],true))
            $detail.=form('/manage/services',op('sync').input('provider','',$name,'hidden').input('minutes','فاصله به دقیقه، صفر فقط این بار',setting('sync_'.$name,'0'),'number'),'درخواست همگام‌سازی');
        $s.=card($label,$detail);
    }
    if(service_ready('ai')) $s.=card('دستیار پیش‌نویس',form('/manage/services',op('draft').select_box('id',products_list()),'پیشنهاد توضیح محصول'));
    if(service_ready('ai')) $s.=card('تحلیل فروش، کمبود کالا و خطاهای عملیات',
        '<p>با انتخاب این دکمه آمار ۳۰ روزه فروش، شناسه و موجودی کالا و تعداد خطاها به سرویس دستیار ارسال می‌شود.</p>'.
        form('/manage/services',op('analysis'),'تحلیل آمار').nl2br(e(setting('ai_analysis'))));
    foreach(sql('SELECT d.*,p.name FROM drafts d JOIN products p ON p.id=d.product_id') as $d)
        $s.=card('بازبینی • '.$d['name'],form('/manage/services',op('approve').input('title','عنوان پیشنهادی سئو',$d['title'],'text','').input('summary','توضیح پیشنهادی سئو',$d['description'],'text','').'<textarea name="text">'.e($d['body']).'</textarea>','تأیید و انتشار',$d['id']));
    panel('سرویس‌های خارجی و دستیار',$s);
}
