<?php
require dirname(__DIR__).'/vendor/autoload.php';
ob_start(); // Functional requests start a session; keep assertion output buffered.
use App\Repository\BlogCatalog;
use App\Repository\PublicCatalog;

if (getenv('APP_ENV')!=='test' || parse_url(getenv('DATABASE_URL'),PHP_URL_PATH)!=='/site_qa') { throw new RuntimeException('Isolated test DB only.'); }
$kernel=new App\Kernel('test',false);
$kernel->boot();
$db=$kernel->getContainer()->get('doctrine')->getConnection();
$db->beginTransaction();
$baseUrl=rtrim(getenv('DEFAULT_URI'),'/');
function verify(bool $ok, string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
try {
    foreach ([800=>[0,'/blog',1],801=>[800,'/blog/тест-–-аэропорт:-пример',1],802=>[800,'/blog/draft',0]] as $id=>[$parent,$url,$status]) {
        $db->insert('category',['id'=>$id,'parent_id'=>$parent,'name'=>'Test '.$id,'image'=>'content/341.jpg','status'=>$status,'sort_order'=>0]);
        $db->insert('content',['category_id'=>$id,'title'=>'SEO '.$id,'h1'=>'H1 '.$id,'meta_description'=>'Description '.$id,'anons'=>'<p>Полный анонс.</p>','description'=>'<p>Групповые и рейсовые перевозки.</p><h2>Подзаголовок</h2><ul><li><strong>Текст</strong></li></ul><script>alert(1)</script>']);
        $db->insert('alias',['node'=>$id,'url'=>$url,'controller'=>'category','action'=>'view']);
    }
    $db->insert('alias',['node'=>801,'url'=>'/blog/old-alias','controller'=>'category','action'=>'view']);
    $blog=new BlogCatalog($db,new PublicCatalog($db));
    verify(count($blog->pages())===2,'published pages once per category');
    $row=$blog->find('/blog/тест-–-аэропорт:-пример');
    verify($row && $row['title']==='SEO 801' && $row['h1']==='H1 801' && $row['meta_description']==='Description 801','original metadata');
    verify($blog->find('/blog/old-alias')['url']===$row['url'],'alias resolves directly to canonical');
    verify($blog->find('/blog/draft')===null && $blog->find('/blog/missing')===null,'unpublished and missing excluded');
    verify($blog->find('/blog/%D1%82%D0%B5%D1%81%D1%82')===null,'no repeated URL decoding');
    verify(rawurldecode($row['url'])==='/blog/тест-–-аэропорт:-пример','Unicode dash colon round trip');
    $html=$blog->html($row['description']);
    verify(str_contains($html,'Групповые') && str_contains($html,'<h2>') && str_contains($html,'<strong>') && !str_contains($html,'<script>'),'full text and formatting, scripts removed');
    verify($blog->newSlug('Новая статья!',803)==='новая-статья-803','unique ID based new slug');
    try { $blog->newSlug('Изменённый заголовок',801); throw new RuntimeException('Existing slug replaced'); } catch (LogicException) { echo "PASS: existing aliases never regenerated\n"; }
    foreach (['/blog'=>200,$row['url']=>200,'/blog/draft'=>404,'/blog/missing'=>404,'/blog/old-alias'=>301,'/category/view?id=801'=>301,'/BLOG'=>301,'/blog?page=2'=>301] as $path=>$status) {
        $request=Symfony\Component\HttpFoundation\Request::create('http://untrusted-host.invalid'.$path,'GET',[],[],[],['HTTP_X_FORWARDED_HOST'=>'forwarded-host.invalid']);
        $response=$kernel->handle($request);
        verify($response->getStatusCode()===$status,'Symfony HTTP '.$status.' '.$path);
        if ($status===301) {
            $expected=in_array($path,['/BLOG','/blog?page=2'],true)?'/blog':$row['url'];
            verify($response->headers->get('Location')===$expected,'root relative redirect on the current site');
        }
        if ($status===200) {
            $dom=new DOMDocument();
            @$dom->loadHTML($response->getContent());
            $xpath=new DOMXPath($dom);
            verify($xpath->evaluate('string(//link[@rel="canonical"]/@href)')===$baseUrl.$path,'canonical uses DEFAULT_URI, not HTTP Host: '.$baseUrl);
            verify($xpath->evaluate('string(//meta[@property="og:url"]/@content)')===$baseUrl.$path,'OG URL uses configured base');
            foreach ($xpath->query('//img/@src | //meta[@property="og:image"]/@content | //a[starts-with(@href,"/blog")]/@href') as $attribute) {
                verify(str_starts_with($attribute->value,'/') && !str_starts_with($attribute->value,'//'),'root relative link/image '.$attribute->value);
            }
        }
        $kernel->terminate($request,$response);
    }
    foreach (['/sitemap.xml','/robots.txt'] as $path) {
        $request=Symfony\Component\HttpFoundation\Request::create('http://untrusted-host.invalid'.$path);
        $response=$kernel->handle($request);
        verify($response->getStatusCode()===200,'SEO endpoint HTTP 200 '.$path);
        verify(!str_contains($response->getContent(),'untrusted-host.invalid'),'SEO endpoint ignores HTTP Host '.$path);
        if ($path==='/sitemap.xml') {
            $xml=new DOMDocument();
            verify($xml->loadXML($response->getContent()),'valid sitemap XML');
            $locations=[];
            foreach ($xml->getElementsByTagName('loc') as $location) {
                $locations[]=$location->textContent;
                verify(str_starts_with($location->textContent,$baseUrl.'/') || $location->textContent===$baseUrl,'configured sitemap origin');
            }
            verify(count(array_keys($locations,$baseUrl.$row['url'],true))===1,'published SEF URL once in configured sitemap');
            verify(!in_array($baseUrl.'/blog/draft',$locations,true),'draft excluded from sitemap');
        } else {
            verify(str_starts_with($response->headers->get('Content-Type'),'text/plain'),'robots plain text');
            verify(str_contains($response->getContent(),'Sitemap: '.$baseUrl.'/sitemap.xml'),'robots uses configured sitemap URL');
            verify(!str_contains($response->getContent(),'&amp;'),'robots is not HTML escaped');
        }
        $kernel->terminate($request,$response);
    }
    $db->executeStatement('UPDATE category SET status=0 WHERE id=800');
    verify($blog->pages()===[],'unpublished blog hides its articles');
} finally { $db->rollBack(); $kernel->shutdown(); ob_end_flush(); }
