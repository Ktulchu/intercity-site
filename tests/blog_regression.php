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
    foreach (['/blog'=>200,$row['url']=>200,'/blog/draft'=>404,'/blog/missing'=>404,'/blog/old-alias'=>301,'/category/view?id=801'=>301,'/BLOG'=>301] as $path=>$status) {
        $request=Symfony\Component\HttpFoundation\Request::create($path);
        $response=$kernel->handle($request);
        verify($response->getStatusCode()===$status,'Symfony HTTP '.$status.' '.$path);
        if ($status===301) {
            $expected=BlogCatalog::ORIGIN.($path==='/BLOG'?'/blog':$row['url']);
            verify($response->headers->get('Location')===$expected,'direct production canonical redirect');
        }
        $kernel->terminate($request,$response);
    }
    $db->executeStatement('UPDATE category SET status=0 WHERE id=800');
    verify($blog->pages()===[],'unpublished blog hides its articles');
} finally { $db->rollBack(); $kernel->shutdown(); ob_end_flush(); }
