<?php
declare(strict_types=1);

const STORE_NAME='کیمیا درمان';
const MAP_SIZE=5000;
const STORE_DESCRIPTION='خرید عمده و خرده تجهیزات پزشکی از کیمیا درمان، مشاهده قیمت و موجودی محصولات و ثبت درخواست خرید سازمانی.';

function origin(): string {
    $domain=strtolower(trim((string)getenv('DOMAIN')));
    return 'https://'.(filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)?$domain:'localhost');
}
function excerpt(string $s, int $limit=165): string {
    $s=trim(preg_replace('/\s+/u',' ',$s)??'');
    if(preg_match('/^(.{1,'.$limit.'})./us',$s,$match)) return rtrim($match[1]).'…';
    return $s;
}
function listing_page(): int {
    $raw=$_GET['page']??'1';
    if(!is_string($raw)||!preg_match('/^[1-9][0-9]{0,7}$/D',$raw)) fail('صفحه یافت نشد.',404);
    return (int)$raw;
}
function listing_link(string $path,int $page): string {
    return $page<=1?$path:$path.(str_contains($path,'?')?'&':'?').'page='.$page;
}
function pagination(string $base,int $page,bool $more): string {
    if($page===1 && !$more) return '';
    $s='<nav aria-label="صفحه‌بندی" class="pager">';
    if($page>1) $s.='<a rel="prev" href="'.e(listing_link($base,$page-1)).'">صفحه قبل</a>';
    $s.='<span aria-current="page">صفحه '.$page.'</span>';
    if($more) $s.='<a rel="next" href="'.e(listing_link($base,$page+1)).'">صفحه بعد</a>';
    return $s.'</nav>';
}
function site_entity(): array {
    return ['@type'=>'Organization','@id'=>origin().'/#organization','name'=>STORE_NAME,'url'=>origin().'/'];
}
function layout_meta(string $heading): string {
    global $meta;
    $public=isset($meta['path']) && http_response_code()===200 && in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true);
    $title=$meta['title']??$heading;
    if(!str_contains($title,STORE_NAME)) $title.=' | '.STORE_NAME;
    $head='<title>'.e($title).'</title>';
    if(!$public){
        header('X-Robots-Tag: noindex, nofollow');
        return $head.'<meta name="robots" content="noindex, nofollow">';
    }
    $url=origin().$meta['path'];
    $desc=excerpt($meta['description']?:$heading);
    $head.='<link rel="canonical" href="'.e($url).'"><meta name="description" content="'.e($desc).'">'.
        '<meta name="robots" content="index, follow, max-image-preview:large">';
    $properties=['og:title'=>$title,'og:description'=>$desc,'og:url'=>$url,'og:locale'=>'fa_IR',
        'og:type'=>$meta['type']??'website','og:site_name'=>STORE_NAME];
    $tags=['twitter:card'=>isset($meta['image'])?'summary_large_image':'summary','twitter:title'=>$title,'twitter:description'=>$desc];
    if(isset($meta['image'])){
        $properties['og:image']=$tags['twitter:image']=$meta['image'];
        $properties['og:image:alt']=$tags['twitter:image:alt']=$heading;
    }
    foreach($properties as $key=>$value) $head.='<meta property="'.$key.'" content="'.e($value).'">';
    foreach($tags as $key=>$value) $head.='<meta name="'.$key.'" content="'.e($value).'">';
    if($meta['path']==='/' && ($verify=setting('search_verify'))!=='')
        $head.='<meta name="google-site-verification" content="'.e($verify).'">';
    foreach($meta['schema']??[] as $node){
        $head.='<script type="application/ld+json">'.json_encode(['@context'=>'https://schema.org']+$node,
            JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_THROW_ON_ERROR).'</script>';
    }
    return $head;
}
function crumbs(array $trail): string {
    global $meta;
    $nodes=[];$links=[];
    foreach([['/',STORE_NAME],...$trail] as [$path,$label]){
        $nodes[]=['@type'=>'ListItem','position'=>count($nodes)+1,'name'=>$label,'item'=>origin().$path];
        $links[]='<a href="'.e($path).'">'.e($label).'</a>';
    }
    $meta['schema'][]=['@type'=>'BreadcrumbList','itemListElement'=>$nodes];
    return '<nav class="crumbs" aria-label="مسیر صفحه">'.implode(' <span aria-hidden="true">‹</span> ',$links).'</nav>';
}
function public_id(): int {
    $raw=$_GET['id']??'';
    if(!is_string($raw)||!preg_match('/^[1-9][0-9]{0,18}$/D',$raw)||(string)(int)$raw!==$raw) fail('صفحه یافت نشد.',404);
    return (int)$raw;
}
function item_schema(array $rows,string $prefix): array {
    $items=[];
    foreach($rows as $r) $items[]=['@type'=>'ListItem','position'=>count($items)+1,'url'=>origin().$prefix.$r['id'],'name'=>$r['name']??$r['title']];
    return ['@type'=>'ItemList','itemListElement'=>$items];
}
function seo_listing(string $base,int $page,string $title,string $desc,array $rows,string $prefix): void {
    global $meta;
    if(!$rows && $page>1) fail('صفحه یافت نشد.',404);
    if(!$rows && $base!=='/') return;
    $suffix=$page>1?' • صفحه '.$page:'';
    $meta=['path'=>listing_link($base,$page),'title'=>$title.$suffix,'description'=>$desc.$suffix,'schema'=>[]];
    if($rows) $meta['schema'][]=item_schema($rows,$prefix);
    if($base==='/' && $page===1){
        $meta['schema'][]=site_entity();
        $meta['schema'][]=['@type'=>'WebSite','name'=>STORE_NAME,'url'=>origin().'/','inLanguage'=>'fa-IR','publisher'=>['@id'=>origin().'/#organization']];
    }
}
function article_pages(): never {
    global $meta;
    if(isset($_GET['id'])){
        $id=public_id();
        $a=row('SELECT * FROM articles WHERE id=?',[$id]);
        if(!$a) fail('مطلب یافت نشد.',404);
        $path='/articles?id='.$id;
        $desc=setting('article_desc_'.$id)?:excerpt($a['body']);
        $published=(new DateTimeImmutable($a['created_at']))->format(DATE_ATOM);
        $meta=['path'=>$path,'type'=>'article','title'=>setting('article_title_'.$id)?:$a['title'],'description'=>$desc,
            'schema'=>[['@type'=>'Article','headline'=>$a['title'],'description'=>$desc,'mainEntityOfPage'=>origin().$path,
                'datePublished'=>$published,'inLanguage'=>'fa-IR','publisher'=>site_entity()]]];
        $s=crumbs([['/articles','مجله'],[$path,$a['title']]]);
        $s.='<article class="card"><time datetime="'.e($published).'">'.e(substr($published,0,10)).'</time><p>'.nl2br(e($a['body'])).'</p></article>';
        page($a['title'],$s);
    }
    $page=listing_page();
    $rows=sql('SELECT id,title,left(body,350) AS summary FROM articles ORDER BY id DESC LIMIT 13 OFFSET ?',[($page-1)*12])->fetchAll();
    $items=array_slice($rows,0,12);
    seo_listing('/articles',$page,'مجله کیمیا درمان','فهرست مقالات کیمیا درمان درباره محصولات و تجهیزات پزشکی',$items,'/articles?id=');
    $s='';
    foreach($items as $a)
        $s.='<article class="card"><h2><a href="/articles?id='.$a['id'].'">'.e($a['title']).'</a></h2><p>'.e(excerpt($a['summary'],220)).'</p></article>';
    page('مجله کیمیا درمان',($s?:'هنوز مطلبی منتشر نشده است.').pagination('/articles',$page,count($rows)>12));
}
function category_nav(): string {
    $s='';
    foreach(sql('SELECT name,slug FROM categories c WHERE c.active AND EXISTS (SELECT 1 FROM products p WHERE p.category_id=c.id AND p.active) ORDER BY sort_order,name') as $c)
        $s.='<a href="/category/'.rawurlencode($c['slug']).'">'.e($c['name']).'</a>';
    return $s?'<nav class="category-links" aria-label="دسته‌بندی محصولات">'.$s.'</nav>':'';
}
function category_page(string $slug,array $customer): never {
    $cat=row('SELECT id,slug,name,description FROM categories WHERE active AND slug=?',[$slug]);
    if(!$cat) fail('دسته‌بندی یافت نشد.',404);
    $page=listing_page();$base='/category/'.$slug;
    $rows=sql('SELECT * FROM catalog WHERE active AND category_id=? ORDER BY id DESC LIMIT 25 OFFSET ?',[$cat['id'],($page-1)*24])->fetchAll();
    if(!$rows) fail('دسته‌بندی محصول فعالی ندارد.',404);
    $items=array_slice($rows,0,24);
    $desc=$cat['description']?:'مشاهده محصولات، قیمت و موجودی '.$cat['name'].' در فروشگاه کیمیا درمان';
    seo_listing($base,$page,setting('category_title_'.$cat['id'])?:$cat['name'],$desc,$items,'/product?id=');
    $s=crumbs([[$base,$cat['name']]]).'<p>'.e($desc).'</p><div class="grid products">';
    foreach($items as $p) $s.=product_tile($p,$customer);
    page($cat['name'],$s.'</div>'.pagination($base,$page,count($rows)>24));
}

function public_product(array $p,array $customer): string {
    global $meta;
    $id=$p['id'];$path='/product?id='.$id;
    $cat=$p['category_id']?row('SELECT name,slug FROM categories WHERE id=? AND active',[$p['category_id']]):[];
    $desc=$p['seo_description']?:($p['description']?:'قیمت، موجودی و خرید '.$p['name'].' از کیمیا درمان');
    $data=['@type'=>'Product','name'=>$p['name'],'url'=>origin().$path,'description'=>excerpt($desc)];
    if($p['price_text']==='') $data['offers']=['@type'=>'Offer','url'=>origin().$path,'priceCurrency'=>'IRR','price'=>unit_price($p,1,[]),
            'availability'=>'https://schema.org/'.($p['available']?'InStock':'OutOfStock'),'seller'=>site_entity()];
    if($p['sku']!==null && $p['sku']!=='') $data['sku']=$p['sku'];
    $meta=['type'=>'product','title'=>$p['seo_title']?:$p['name'],'path'=>$path,'description'=>$desc];
    if($p['picture']) $meta['image']=$data['image']=origin().'/image?id='.$id;
    $trail=[];
    if($cat){
        $trail[]=['/category/'.rawurlencode($cat['slug']),$cat['name']];
        $data['category']=$cat['name'];
    }
    $meta['schema']=[$data];
    $trail[]=[$path,$p['name']];
    return crumbs($trail).product_tile($p,$customer,true);
}
function site_map(string $path): never {
    $root=origin();
    if($path==='/robots.txt'){
        header('Content-Type: text/plain; charset=utf-8');
        echo "User-agent: *\nAllow: /\nSitemap: $root/sitemap.xml\n";exit;
    }
    // Keep inactive products, private resources and empty sections out of the index.
    $urls="SELECT 0 AS kind, 0::bigint AS id, '/' AS path, false AS image
        UNION ALL SELECT 1,0,'/articles',false WHERE EXISTS(SELECT FROM articles)
        UNION ALL SELECT 2,c.id,'/category/'||c.slug,false FROM categories c
            WHERE c.active AND EXISTS(SELECT FROM products p WHERE p.category_id=c.id AND p.active)
        UNION ALL SELECT 3,p.id,'/product?id='||p.id,EXISTS(SELECT FROM files f WHERE f.kind='image' AND f.owner_id=p.id)
            FROM products p WHERE p.active
        UNION ALL SELECT 4,a.id,'/articles?id='||a.id,false FROM articles a";
    $pages=(int)ceil(val("SELECT count(*) FROM ($urls) listed")/MAP_SIZE);
    $part=1;
    if($path!=='/sitemap.xml'){
        if(!preg_match('~^/sitemap-([1-9][0-9]{0,7})\.xml$~D',$path,$m) || (int)$m[1]>$pages) fail('نقشه یافت نشد.',404);
        $part=(int)$m[1];
    }
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    if($path==='/sitemap.xml' && $pages>1){
        echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        for($i=1;$i<=$pages;$i++) echo '<sitemap><loc>'.$root.'/sitemap-'.$i.'.xml</loc></sitemap>';
        echo '</sitemapindex>';exit;
    }
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">';
    foreach(sql("SELECT * FROM ($urls) listed ORDER BY kind,id LIMIT ? OFFSET ?",[MAP_SIZE,($part-1)*MAP_SIZE]) as $r){
        echo '<url><loc>'.htmlspecialchars($root.$r['path'],ENT_XML1,'UTF-8').'</loc>';
        if($r['image']) echo '<image:image><image:loc>'.$root.'/image?id='.$r['id'].'</image:loc></image:image>';
        echo '</url>';
    }
    echo '</urlset>';exit;
}
