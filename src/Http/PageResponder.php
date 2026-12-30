<?php
namespace App\Http;
use App\Repository\PublicCatalog;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PageResponder
{
    public function __construct(private readonly Environment $twig, private readonly PublicCatalog $catalog, #[Autowire('%env(DEFAULT_URI)%')] private readonly string $siteUri) {}
    public function render(string $template, array $data = [], int $status = 200): Response
    {
        return new Response($this->twig->render($template, array_merge(['site' => $this->catalog->settings(), 'navigation' => $this->catalog->navigation(), 'canonical_root' => rtrim($this->siteUri,'/'), 'max_bot_url'=>\App\Service\MaxTransferLink::BOT_URL, 'max_qr_url'=>(new \App\Service\MaxTransferLink())->qrImageUrl()], $data)), $status, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
