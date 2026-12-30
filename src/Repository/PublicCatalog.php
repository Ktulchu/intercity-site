<?php
namespace App\Repository;

use Doctrine\DBAL\Connection;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class PublicCatalog
{
    public function __construct(private readonly Connection $db) {}

    public function settings(): array
    {
        $config = $this->db->fetchAssociative('SELECT name,email,phone,city,adress,geolocation,brend,logo,description,politika FROM config WHERE id=1') ?: [];
        foreach ($this->db->fetchAllAssociative("SELECT param,`value`,`default` FROM settings WHERE param IN ('config.sitename','config.brend','config.logo','config.phone','config.email','config.city')") as $row) {
            $config[substr($row['param'], 7)] = $row['value'] !== '' ? $row['value'] : $row['default'];
        }
        $config['sitename'] = $config['sitename'] ?? $config['name'] ?? 'InterCity — трансфер в аэропорты';
        $config['image'] = $this->image((string) ($config['brend'] ?? '')) ?: '/images/InterCity.png';
        return $config;
    }

    public function navigation(): array
    {
        return array_values(array_filter($this->db->fetchAllAssociative("SELECT c.id,c.parent_id,c.name,a.url FROM category c JOIN alias a ON a.node=c.id AND a.controller='category' WHERE c.status=1 AND c.top_menu='1' ORDER BY c.sort_order,c.id"), fn ($row) => $this->allowedUrl($row['url'])));
    }

    public function home(): ?array
    {
        $row = $this->db->fetchAssociative("SELECT c.id,c.name,c.image,t.* FROM category c LEFT JOIN content t ON t.category_id=c.id WHERE c.status=1 AND c.settings='home' LIMIT 1");
        return $row ?: null;
    }

    public function page(string $path): ?array
    {
        if (!$this->allowedUrl($path)) { return null; }
        $row = $this->db->fetchAssociative("SELECT c.id,c.parent_id,c.name,c.image,t.*,a.url FROM alias a JOIN category c ON c.id=a.node LEFT JOIN content t ON t.category_id=c.id WHERE a.url=:url AND a.controller='category' AND c.status=1 LIMIT 1", ['url' => $path]);
        return $row ?: null;
    }

    public function byId(int $id): ?array
    {
        $row = $this->db->fetchAssociative("SELECT c.id,c.parent_id,c.name,c.image,t.*,a.url FROM category c LEFT JOIN content t ON t.category_id=c.id LEFT JOIN alias a ON a.node=c.id AND a.controller='category' WHERE c.id=? AND c.status=1 LIMIT 1", [$id]);
        return $row && $this->allowedUrl($row['url'] ?? '') ? $row : null;
    }

    public function children(int $id, int $page = 1): array
    {
        return array_values(array_filter($this->db->fetchAllAssociative("SELECT c.id,c.name,c.image,t.anons,a.url FROM category c JOIN alias a ON a.node=c.id AND a.controller='category' LEFT JOIN content t ON t.category_id=c.id WHERE c.parent_id=? AND c.status=1 ORDER BY c.sort_order,c.id DESC LIMIT 10 OFFSET " . (max(0, $page - 1) * 10), [$id]), fn ($row) => $this->allowedUrl($row['url'])));
    }

    public function allPages(): array
    {
        return array_values(array_filter($this->db->fetchAllAssociative("SELECT c.id,c.parent_id,c.name,a.url,a.date_modyficle FROM category c JOIN alias a ON a.node=c.id AND a.controller='category' WHERE c.status=1 ORDER BY c.sort_order,c.id"), fn ($row) => $this->allowedUrl($row['url'])));
    }

    public function allowedUrl(string $path): bool
    {
        if (preg_match('~^/(?:guest/create|steps/(?:create|step[123])|transfer/(?:create|individual))(?:[/?#]|$)~i', urldecode($path))) { return false; }
        return str_starts_with($path, '/') && !str_starts_with($path, '//') && !preg_match('~(?:oplata|raspisanie|groupe|group|/pay(?:/|$)|sberbank|/admin|/steps/(?:pay|success|fail))~iu', urldecode($path));
    }

    public function html(?string $html): string
    {
        // Known legacy shortcodes are resolved explicitly; no PHP class names from content.
        $html = preg_replace('~\[(?:Raspisanie|ShowRaspisanie|GuestUser|ShowPrice|Map|Navigation|Slideshow|Rubrics|News|Personal|Advanges)\]~iu', '', $html ?? '');
        $sanitizer = new HtmlSanitizer((new HtmlSanitizerConfig())->allowSafeElements()->allowRelativeLinks()->allowRelativeMedias()->allowLinkSchemes(['http', 'https', 'mailto', 'tel']));
        $safe = $sanitizer->sanitize($html);
        $dom = new \DOMDocument();
        if ($safe === '') { return ''; }
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div id="public-content">' . $safe . '</div>', LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($previous);
        foreach (iterator_to_array($dom->getElementsByTagName('a')) as $link) {
            $url = $link->getAttribute('href');
            $path = parse_url($url, PHP_URL_PATH) ?: '';
            if (($path !== '' && !$this->allowedUrl('/'.ltrim($path,'/'))) || preg_match('~sberbank|securepayments|payment_url~i', $url)) {
                $link->parentNode?->removeChild($link);
            }
        }
        foreach (iterator_to_array($dom->getElementsByTagName('p')) as $paragraph) {
            if (preg_match('~группов|онлайн.{0,8}оплат|оплат.{0,8}онлайн~iu', $paragraph->textContent)) { $paragraph->parentNode?->removeChild($paragraph); }
        }
        $container = $dom->getElementById('public-content');
        $result = ''; if ($container) { foreach ($container->childNodes as $child) { $result .= $dom->saveHTML($child); } }
        return $result;
    }

    public function image(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || str_contains($path, '..') || preg_match('~[\x00-\x1f]~', $path)) { return ''; }
        if (!str_starts_with($path, '/')) { $path = '/userdata/images/' . ltrim($path, '/'); }
        $path = str_replace('/userdata/image/', '/userdata/images/', $path);
        return str_starts_with($path, '/userdata/images/') || str_starts_with($path, '/images/') ? $path : '';
    }

    public function cities(): array { return $this->db->fetchAllAssociative('SELECT id_city,city_name_ru FROM cities WHERE status=1 ORDER BY city_order,city_name_ru'); }
    public function stops(): array { return $this->db->fetchAllAssociative('SELECT id_bus,id_city,name FROM basstop WHERE status=1 ORDER BY name'); }
    public function services(): array { return $this->db->fetchAllAssociative('SELECT id,name FROM service WHERE status=1 ORDER BY id'); }
    public function prices(): array
    {
        $pricing=new \App\Service\IndividualPricing($this->db);$rows=[];$now=time();
        foreach ($this->cities() as $city) {
            if ($price=$pricing->findPriceForOrderDate((int)$city['id_city'],$now)) { $rows[]=$price+['city_name_ru'=>$city['city_name_ru']]; }
        }
        return $rows;
    }
}
