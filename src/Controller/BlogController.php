<?php
namespace App\Controller;

use App\Http\PageResponder;
use App\Repository\BlogCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BlogController extends AbstractController
{
    public function __construct(private readonly BlogCatalog $blog, private readonly PageResponder $pages) {}

    #[Route('/blog', name: 'blog_index', methods: ['GET','HEAD'])]
    #[Route('/blog/{slug}', name: 'blog_article', requirements: ['slug'=>'.+'], methods: ['GET','HEAD'])]
    public function show(Request $request): Response
    {
        // Request::getPathInfo is encoded; match the stored alias after ONE decode.
        $path = rawurldecode($request->getPathInfo());
        $row = $this->blog->find($path);
        if (!$row) { throw $this->createNotFoundException('Публикация не найдена.'); }
        if ($path !== rawurldecode($row['url']) || $request->query->has('page') || $request->query->has('id')) {
            return $this->redirect(BlogCatalog::ORIGIN.$row['url'], 301);
        }
        $articles = array_values(array_filter($this->blog->pages(), fn ($p) => $p['url'] !== '/blog'));
        foreach ($articles as &$article) { $article['summary_html'] = $this->blog->html($article['anons']); }
        unset($article);
        return $this->pages->render($row['url'] === '/blog' ? 'blog/index.html.twig' : 'blog/article.html.twig', [
            'content'=>$row, 'articles'=>$articles, 'html'=>$this->blog->html($row['description']),
            'blog_origin'=>BlogCatalog::ORIGIN,
        ]);
    }
}
