<?php
namespace App\Controller;
use App\Http\PageResponder;
use App\Repository\PublicCatalog;
use App\Service\FormGuard;
use App\Service\SiteMailer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ContentController extends AbstractController
{
    public function __construct(private readonly PublicCatalog $catalog, private readonly PageResponder $pages) {}
    #[Route('/contact', name: 'contact', methods: ['GET','POST'])]
    #[Route('/kontakty', name: 'contacts_legacy', methods: ['GET','POST'])]
    #[Route('/site/contact', name: 'contacts_yii', methods: ['GET','POST'])]
    public function contact(Request $request, FormGuard $guard, SiteMailer $mailer): Response
    {
        $errors=[]; $data=$request->request->all('contact');
        if ($request->isMethod('POST')) {
            $guard->check($request,'contact');
            foreach (['name','email','subject','body'] as $field) { if (!is_string($data[$field]??null) || trim($data[$field])==='' || mb_strlen($data[$field])>($field==='body'?5000:250)) { $errors[]='Заполните все поля обращения.'; break; } }
            if (!filter_var($data['email']??'',FILTER_VALIDATE_EMAIL)) { $errors[]='Проверьте email.'; }
            if (!$errors) {
                $settings=$this->catalog->settings();
                if ($mailer->send((string)($settings['email']??''),'Обращение с сайта: '.$data['subject'],$data['name']."\n".$data['body'],$data['email'])) {
                    $this->addFlash('success','Ваше обращение принято. Ожидайте ответа.'); return $this->redirectToRoute('contact');
                }
                $errors[]='Не удалось доставить обращение. Попробуйте позже или позвоните оператору.';
            }
        }
        $page=$this->catalog->byId(9);
        return $this->pages->render('content/contact.html.twig',['content'=>$page,'html'=>$this->catalog->html($page['description']??''),'data'=>$data,'errors'=>$errors],$errors?422:200);
    }
    #[Route('/site/confidecial', name: 'privacy', methods: ['GET'])]
    #[Route('/site/personal-data', name: 'privacy_legacy', methods: ['GET'])]
    public function privacy(): Response
    {
        return $this->pages->render('content/page.html.twig',['content'=>['name'=>'Условия обработки персональных данных','title'=>'Условия обработки персональных данных'],'html'=>$this->catalog->html($this->catalog->settings()['politika']??''),'children'=>[],'parents'=>[],'page_number'=>1]);
    }
    #[Route('/sitemap', name: 'sitemap', methods: ['GET'])]
    public function sitemap(): Response { return $this->pages->render('content/sitemap.html.twig',['urls'=>$this->catalog->allPages()]); }
    #[Route('/robots.txt', name: 'robots_txt', methods: ['GET','HEAD'])]
    public function robots(): Response
    {
        return new Response($this->renderView('content/robots.txt.twig', [
            'canonical_root'=>rtrim($this->getParameter('site_uri'),'/'),
        ]),200,['Content-Type'=>'text/plain; charset=UTF-8']);
    }
    #[Route('/sitemap.xml', name: 'sitemap_xml', methods: ['GET'])]
    #[Route('/saitmap.xml', name: 'sitemap_typo', methods: ['GET'])]
    #[Route('/site/xml', name: 'sitemap_legacy', methods: ['GET'])]
    public function xml(Request $request, \App\Repository\BlogCatalog $blog): Response
    {
        $root=rtrim($this->getParameter('site_uri'),'/');
        $body='<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.htmlspecialchars($root,ENT_XML1).'</loc></url>';
        foreach ($this->catalog->allPages() as $row) {
            if ($row['url']==='/' || preg_match('~^/blog(?:/|$)~',rawurldecode($row['url']))) { continue; }
            $body.='<url><loc>'.htmlspecialchars($root.$row['url'],ENT_XML1).'</loc></url>';
        }
        $body.=$this->renderView('blog/sitemap.xml.twig',['pages'=>$blog->pages(),'canonical_root'=>$root]);
        return new Response($body.'</urlset>',200,['Content-Type'=>'application/xml; charset=UTF-8']);
    }
    #[Route('/category/view', name: 'category_legacy', methods: ['GET'])]
    public function legacy(Request $request, \App\Repository\BlogCatalog $blog): Response
    {
        $row=$this->catalog->byId($request->query->getInt('id'));
        if (!$row || !$row['url']) { throw $this->createNotFoundException(); }
        if (preg_match('~^/blog(?:/|$)~',rawurldecode($row['url']))) {
            $publication=$blog->find(rawurldecode($row['url']));
            if (!$publication) { throw $this->createNotFoundException(); }
            return $this->redirect($publication['url'],301);
        }
        return $this->redirect($row['url'],301);
    }
    #[Route('/{path}', name: 'content_page', requirements: ['path'=>'.+'], methods: ['GET'], priority: -100)]
    public function page(string $path, Request $request, \App\Repository\BlogCatalog $blog): Response
    {
        $row=$this->catalog->page('/'.$path);
        if (!$row) { throw $this->createNotFoundException('Страница не найдена.'); }
        // MySQL's legacy collation is case-insensitive. Never serve a second blog
        // template through the generic CMS fallback (e.g. /BLOG/...).
        if (preg_match('~^/blog(?:/|$)~',rawurldecode($row['url']))) {
            $publication=$blog->find(rawurldecode($row['url']));
            if (!$publication) { throw $this->createNotFoundException(); }
            return $this->redirect($publication['url'],301);
        }
        $page=max(1,$request->query->getInt('page',1)); $parents=[]; $parent=(int)$row['parent_id']; $seen=[];
        while ($parent && !isset($seen[$parent])) { $seen[$parent]=true; $p=$this->catalog->byId($parent); if (!$p) { break; } array_unshift($parents,$p); $parent=(int)$p['parent_id']; }
        return $this->pages->render('content/page.html.twig',['content'=>$row,'html'=>$this->catalog->html($row['description']??''),'children'=>$this->catalog->children((int)$row['id'],$page),'parents'=>$parents,'page_number'=>$page,'prices'=>$path==='ceny'?$this->catalog->prices():[]]);
    }
}
