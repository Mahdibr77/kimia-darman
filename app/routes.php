<?php
declare(strict_types=1);
foreach(['core','orders','store','account','inventory','office','services','operations','gateway','import','seo','seo-panel'] as $module) require_once __DIR__.'/'.$module.'.php';
verify_devices();
authorize($path,$method);
if($path==='/management' && isset($_SESSION['admin_role'])){
    if($_SESSION['admin_role']==='sales') go('/manage/sales');
    if($_SESSION['admin_role']==='warehouse') go('/manage/inventory');
}
if($path==='/gateway' && $method==='POST') gateway();
account_routes($path,$method);
store_routes($path,$method);
match($path){
    '/manage/barcode'=>barcode(),
    '/manage/inventory'=>inventory($method),
    '/manage/pricing'=>pricing($method),
    '/manage/reports'=>sales_report(),
    '/manage/sales'=>shipping_page($method),
    '/manage/support'=>support($method),
    '/manage/finance'=>finance($method),
    '/manage/export'=>export_ledger(),
    '/manage/security'=>security_page($method),
    '/manage/seo'=>seo_panel($method),
    '/manage/content'=>content_page($method),
    '/manage/services'=>services_page($method),
    '/manage/operations','/manage/log'=>operations($method,$path),
    default=>null
};
