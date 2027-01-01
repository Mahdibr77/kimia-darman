<?php
declare(strict_types=1);

function save_seo(): never {
    $op=field('op',20);
    $title=field('title',150,false);
    $desc=field('description',500,false);
    db()->beginTransaction();
    if($op==='home'){
        $verify=field('verify',200,false);
        if($verify!=='' && !preg_match('/^[A-Za-z0-9_-]+={0,2}$/D',$verify)) fail('فقط مقدار کد تأیید را وارد کنید.');
        save_setting('home_title',$title);
        save_setting('home_desc',$desc);
        save_setting('search_verify',$verify);
    }else{
        $id=num('id',1);
        if($op==='category'){
            if(!sql('UPDATE categories SET description=? WHERE id=?',[$desc,$id])->rowCount()) fail('دسته یافت نشد.',404);
            save_setting('category_title_'.$id,$title);
        }elseif($op==='article'){
            if(!val('SELECT id FROM articles WHERE id=? FOR UPDATE',[$id])) fail('مقاله یافت نشد.',404);
            save_setting('article_title_'.$id,$title);
            save_setting('article_desc_'.$id,$desc);
        }elseif($op==='product'){
            $category=num('category_id',0,1000000000,0)?:null;
            if($category && !val('SELECT id FROM categories WHERE id=? AND active',[$category])) fail();
            $changed=sql('UPDATE products SET seo_title=?,seo_description=?,category_id=?,description=?,updated_at=now() WHERE id=?',
                [$title,$desc,$category,field('body',30000,false),$id]);
            if(!$changed->rowCount()) fail('محصول یافت نشد.',404);
            if(!empty($_FILES['file']['name'])) store_document('image',$id);
        }else fail();
    }
    db()->commit();
    go('/manage/seo');
}
function seo_editor(string $type,array $r,string $title,string $desc,string $extra=''): string {
    $name=$r['name']??$r['title'];
    $inputs=op($type).input('title','عنوان در جست‌وجو',$title,'text','maxlength="150" placeholder="'.e($name).'"').
        '<label>توضیحات در جست‌وجو<textarea name="description" maxlength="500">'.e($desc).'</textarea></label>';
    return '<details id="'.$type.'-'.$r['id'].'"><summary>'.e($name).'</summary>'.
        form('/manage/seo',$inputs.$extra,'ذخیره',$r['id']).'</details>';
}
function seo_panel(string $method): never {
    if($method==='POST') save_seo();
    $title=setting('home_title')?:'فروشگاه کیمیا درمان';
    $description=setting('home_desc')?:STORE_DESCRIPTION;
    $verify=setting('search_verify');
    $s='<div class="seo-tools"><a href="/sitemap.xml">نقشه سایت</a><a href="/robots.txt">راهنمای خزنده‌ها</a>'.
        '<a href="https://search.google.com/search-console" target="_blank" rel="noopener noreferrer">Search Console</a>'.
        '<a href="https://search.google.com/test/rich-results" target="_blank" rel="noopener noreferrer">بررسی داده‌های ساختاریافته</a></div>';
    $s.=card('پیش‌نمایش صفحه اصلی','<small dir="ltr">'.e(origin()).'/</small><h3>'.e($title).'</h3><p>'.e(excerpt($description)).'</p>'.
        '<small>عنوان و خلاصه نهایی را موتور جست‌وجو انتخاب می‌کند.</small>'.
        form('/manage/seo',op('home').input('title','عنوان صفحه اصلی',$title,'text','maxlength="150"').
        '<label>توضیحات صفحه اصلی<textarea name="description" maxlength="500">'.e($description).'</textarea></label>'.
        input('verify','کد تأیید مالکیت Google Search Console',$verify,'text','maxlength="200"'),'ذخیره تنظیمات'));
    $counts=row("SELECT count(*) AS total,count(*) FILTER (WHERE NOT picture) AS images,
        count(*) FILTER (WHERE trim(description)='') AS descriptions,
        count(*) FILTER (WHERE category_id IS NULL) AS uncategorized FROM catalog WHERE active");
    $s.='<div class="grid">';
    foreach(['total'=>'محصول فعال','images'=>'بدون تصویر','descriptions'=>'بدون شرح محصول','uncategorized'=>'بدون دسته‌بندی'] as $key=>$label)
        $s.=card($label,'<strong class="price">'.$counts[$key].'</strong>');
    $s.='</div>';
    $duplicates=sql("SELECT coalesce(nullif(trim(seo_title),''),name) AS label,count(*) FROM products WHERE active GROUP BY 1 HAVING count(*)>1 ORDER BY 2 DESC LIMIT 50")->fetchAll();
    if($duplicates) $s.=report('عنوان‌های تکراری محصولات',['عنوان','تعداد'],$duplicates);
    $categories=sql('SELECT id,slug,name,description FROM categories WHERE active ORDER BY name')->fetchAll();
    $options=[0=>'بدون دسته‌بندی']; $category_forms='';
    foreach($categories as $cat){
        $options[$cat['id']]=$cat['name'];
        $category_forms.=seo_editor('category',$cat,setting('category_title_'.$cat['id']),$cat['description']);
    }
    $s.=card('دسته‌بندی‌ها',$category_forms?:'در بخش مدیریت، دسته‌بندی بسازید.');
    $articles='';
    $metadata=sql("SELECT setting_key,setting_value FROM site_settings WHERE setting_key LIKE 'article_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach(sql('SELECT id,title FROM articles ORDER BY id DESC') as $a)
        $articles.=seo_editor('article',$a,$metadata['article_title_'.$a['id']]??'',$metadata['article_desc_'.$a['id']]??'');
    $s.=card('مقاله‌ها',$articles?:'در بخش محتوا و ظاهر، مقاله منتشر کنید.');
    $page=listing_page();
    $rows=sql("SELECT id,name,description,seo_title,seo_description,category_id,picture FROM catalog WHERE active
        ORDER BY (NOT picture OR trim(description)='' OR category_id IS NULL) DESC,id DESC LIMIT 31 OFFSET ?",[($page-1)*30])->fetchAll();
    $forms='';
    foreach(array_slice($rows,0,30) as $p){
        $issues=[];
        if(!$p['picture']) $issues[]='تصویر';
        if(trim($p['description'])==='') $issues[]='شرح';
        if(!$p['category_id']) $issues[]='دسته‌بندی';
        $forms.='<small>'.($issues?'نیاز به تکمیل '.implode('، ',$issues):'').'</small>'.
            seo_editor('product',$p,$p['seo_title'],$p['seo_description'],
            '<label>دسته‌بندی'.select_box('category_id',$options,(string)($p['category_id']??0)).'</label>'.
            '<label>شرح قابل مشاهده در فروشگاه<textarea name="body" maxlength="30000">'.e($p['description']).'</textarea></label>'.
            input('file','تصویر جدید تا ۲ مگابایت','','file','accept="image/png,image/jpeg,image/webp"').
            '<a target="_blank" rel="noopener" href="/product?id='.$p['id'].'">مشاهده محصول</a> ');
    }
    $s.=card('محصولات فعال',$forms.pagination('/manage/seo',$page,count($rows)>30));
    $s.=card('وضعیت اینماد','نماد تأییدشده‌ای در این فروشگاه ثبت نشده است. نشان اعتماد در سایت نمایش داده نمی‌شود.');
    panel('سئوی سایت','<div class="seo-panel">'.$s.'</div>');
}
