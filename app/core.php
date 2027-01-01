<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');
function sql(string $query, array $args=[]): PDOStatement {
    $s=db()->prepare($query);
    $s->execute($args);
    return $s;
}
function row(string $q,array $args=[]): array { return sql($q,$args)->fetch() ?: []; }
function val(string $q,array $args=[]): mixed { return sql($q,$args)->fetchColumn(); }
function setting(string $key,string $default=''): string {
    $v=val('SELECT setting_value FROM site_settings WHERE setting_key=?',[$key]);
    return $v===false ? $default : (string)$v;
}
function save_setting(string $key,string $v): void {
    sql('INSERT INTO site_settings(setting_key,setting_value) VALUES(?,?) ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value,updated_at=now()',[$key,$v]);
}
function fail(string $why='اطلاعات وارد شده را بررسی کنید.',int $code=422): never {
    if(db()->inTransaction()) db()->rollBack();
    http_response_code($code);
    page('عملیات انجام نشد','<section class="card">'.e($why).'</section>');
}
function go(string $path): never { header("Location: $path"); exit; }
function field(string $name,int $max=240,bool $required=true): string {
    $s=trim(post_text($name));
    if(($required && $s==='') || strlen($s)>4*$max || preg_match_all('/./us',$s)>$max) fail();
    return $s;
}
function num(string $name,int $min=0,int $max=1000000000000,?int $default=null): int {
    $s=trim(post_text($name));
    if($s==='' && $default!==null) return $default;
    if(!preg_match('/^-?[0-9]{1,15}$/D',$s) || (int)$s<$min || (int)$s>$max) fail();
    return (int)$s;
}
function form(string $action,string $fields,string $button,int $id=0): string {
    $hidden=$id?'<input type="hidden" name="id" value="'.$id.'">':'';
    return '<form method="post" action="'.e($action).'" enctype="multipart/form-data">'.csrf().$hidden.$fields.'<button>'.e($button).'</button></form>';
}
function input(string $key,string $title,mixed $value='',string $type='text',string $attrs='required'): string {
    return '<label>'.e($title).'<input type="'.e($type).'" name="'.e($key).'" value="'.e((string)$value).'" '.$attrs.'></label>';
}
function select_box(string $name,array $items,string $current=''): string {
    $s='<select name="'.e($name).'">';
    foreach($items as $k=>$v) $s.='<option value="'.e((string)$k).'"'.((string)$k===$current?' selected':'').'>'.e($v).'</option>';
    return $s.'</select>';
}
function card(string $heading,string $content): string {
    return '<section class="card"><h2>'.e($heading).'</h2>'.$content.'</section>';
}
function report(string $title,array $labels,iterable $rows): string {
    $s='<div class="scroll"><table><thead><tr>';
    foreach($labels as $l) $s.='<th>'.e($l).'</th>';
    $s.='</tr></thead><tbody>';
    foreach($rows as $r){
        $s.='<tr>';
        foreach($r as $v) $s.='<td>'.e((string)$v).'</td>';
        $s.='</tr>';
    }
    return card($title,$s.'</tbody></table></div>');
}
function audit(string $action,string $detail=''): void {
    sql('INSERT INTO admin_audit_log(admin_id,action,detail) VALUES(?,?,?)',[$_SESSION['admin_id']??null,$action,$detail]);
}
function notice(?int $id,string $message): void {
    sql('INSERT INTO notices(customer_id,message) VALUES(?,?)',[$id,$message]);
}
function customer(): array {
    return isset($_SESSION['customer_id']) ? row('SELECT * FROM customers WHERE id=? AND is_active',[$_SESSION['customer_id']]) : [];
}
function require_customer(): int {
    if(!$c=customer()) go('/account');
    return (int)$c['id'];
}
function register_device(string $type,int $id): void {
    if(isset($_SESSION[$type.'_device'])) sql('DELETE FROM devices WHERE token=?',[$_SESSION[$type.'_device']]);
    session_regenerate_id(true);
    $_SESSION['csrf']=bin2hex(random_bytes(32));
    $token=bin2hex(random_bytes(32));
    $_SESSION[$type.'_device']=$token;
    sql("INSERT INTO devices({$type}_id,token,agent) VALUES(?,?,?)",[$id,$token,substr(preg_replace('/[^\x20-\x7E]/','',$_SERVER['HTTP_USER_AGENT']??''),0,180)]);
}
function revoke_devices(string $type,int $id): void {
    sql("DELETE FROM devices WHERE {$type}_id=?",[$id]);
}
function logout_devices(): void {
    foreach(['customer','admin'] as $type){
        if(isset($_SESSION[$type.'_device'])) sql('DELETE FROM devices WHERE token=?',[$_SESSION[$type.'_device']]);
    }
    $_SESSION=[];
}
function verify_devices(): void {
    foreach(['customer','admin'] as $t){
        if(!isset($_SESSION[$t.'_id'])) continue;
        $valid=val("UPDATE devices SET seen=now() WHERE {$t}_id=? AND token=? AND seen>now()-interval '12 hours' RETURNING id",
            [$_SESSION[$t.'_id'],$_SESSION[$t.'_device']??'']);
        if($t==='admin'){
            $role=val('SELECT role FROM admin_users WHERE id=? AND is_active',[$_SESSION['admin_id']]);
            if(!$role) $valid=false;
            else $_SESSION['admin_role']=$role;
        } elseif(!customer()) $valid=false;
        if(!$valid){ logout_devices();session_regenerate_id(true);go($t==='admin'?'/management':'/account'); }
    }
}
function throttle(string $key,int $max=8): void {
    $bucket=hash('sha256',$key);
    $hits=val("INSERT INTO attempts VALUES(?,1,now()) ON CONFLICT(bucket) DO UPDATE SET
        hits=CASE WHEN attempts.started<now()-interval '10 minutes' THEN 1 ELSE attempts.hits+1 END,
        started=CASE WHEN attempts.started<now()-interval '10 minutes' THEN now() ELSE attempts.started END RETURNING hits",[$bucket]);
    if($hits>$max) fail('درخواست‌های زیاد. ده دقیقه دیگر تلاش کنید.',429);
}
function authorize(string $path,string $method): void {
    if(!str_starts_with($path,'/admin/') && !str_starts_with($path,'/manage/')) return;
    if(in_array($path,['/admin/login','/admin/logout'],true)) return;
    $role=$_SESSION['admin_role']??'';
    $sales=['/manage/sales','/manage/support','/manage/label','/admin/order-status'];
    $warehouse=['/manage/inventory','/manage/barcode','/admin/stock-adjust','/manage/label'];
    $owner=['/manage/security','/manage/operations','/manage/finance','/manage/services','/manage/export','/manage/log','/manage/document'];
    if(!isset($_SESSION['admin_id']) || !match($role){
        'superadmin'=>true,'manager'=>!in_array($path,$owner,true),
        'sales'=>in_array($path,$sales,true),'warehouse'=>in_array($path,$warehouse,true),default=>false
    }) fail('دسترسی غیرمجاز',403);
    if($method==='POST'){
        check_csrf();
        audit('request:'.$path,'id='.(int)post_text('id').' '.substr(preg_replace('/[^a-z_]/','',post_text('op')),0,30));
    }
}
set_exception_handler(function(Throwable $err){
    error_log('Application failure '.get_class($err).' at '.basename($err->getFile()).':'.$err->getLine().' code '.$err->getCode());
    if($err instanceof PDOException && str_starts_with((string)$err->getCode(),'23')) fail('رکورد تکراری است یا با داده‌های موجود سازگار نیست.',409);
    if($err instanceof PDOException && str_starts_with((string)$err->getCode(),'22')) fail();
    fail('خطا در ثبت اطلاعات. دوباره تلاش کنید.',500);
});
