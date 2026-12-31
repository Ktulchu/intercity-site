<?php
namespace App\Repository;

use Doctrine\DBAL\Connection;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Reads the existing CMS only. Stored aliases are never regenerated. */
final class BlogCatalog
{
    public const ORIGIN = 'https://intercity44.ru';

    public function __construct(private readonly Connection $db, private readonly PublicCatalog $public) {}

    public function pages(): array
    {
        $rows = $this->db->fetchAllAssociative("SELECT c.id,c.parent_id,c.name,c.image,t.*,a.url FROM category c JOIN content t ON t.category_id=c.id JOIN alias a ON a.node=c.id AND a.controller='category' WHERE c.status=1 AND (a.url='/blog' OR a.url LIKE '/blog/%') ORDER BY c.sort_order,c.id DESC,a.id");
        $pages = [];
        foreach ($rows as $row) {
            $path = rawurldecode($row['url']);
            if ($path !== '/blog' && !str_starts_with($path, '/blog/')) { continue; }
            // First existing alias is canonical; additional aliases redirect directly to it.
            $id = (int) $row['id'];
            if (!isset($pages[$id])) {
                $row['url'] = self::encodePath($path);
                $row['image_url'] = $this->public->image($row['image'] ?: 'nofoto.jpg');
                $row['aliases'] = [];
                $pages[$id] = $row;
            }
            $pages[$id]['aliases'][] = $path;
        }
        $root = array_filter($pages, fn ($row) => $row['url'] === '/blog');
        if (!$root) { return []; }
        $rootId = (int) reset($root)['id'];
        return array_values(array_filter($pages, fn ($row) => (int)$row['id'] === $rootId || (int)$row['parent_id'] === $rootId));
    }

    public function find(string $decodedPath): ?array
    {
        foreach ($this->pages() as $row) {
            if (in_array($decodedPath, $row['aliases'], true)) { return $row; }
        }
        return null;
    }

    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    public function html(?string $html): string
    {
        // Keep original paragraphs, lists and emphasis, including historic wording.
        return (new HtmlSanitizer((new HtmlSanitizerConfig())->allowSafeElements()->allowRelativeLinks()->allowRelativeMedias()->allowLinkSchemes(['http','https','mailto','tel'])))->sanitize($html ?? '');
    }

    /** Permanent proposal for NEW content only; persist once through the existing CMS. */
    public function newSlug(string $title, int $categoryId): string
    {
        if ($categoryId < 1) { throw new \InvalidArgumentException('A persisted category ID is required.'); }
        $base = mb_strtolower(trim($title));
        $base = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', $base), '-');
        $slug = (mb_substr($base, 0, 100) ?: 'publication').'-'.$categoryId;
        $path = '/blog/'.$slug;
        $existing = $this->db->fetchAllAssociative("SELECT node,url FROM alias WHERE controller='category'");
        foreach ($existing as $alias) {
            if ((int)$alias['node'] === $categoryId || mb_strtolower(rawurldecode($alias['url'])) === $path) {
                throw new \LogicException('Existing aliases must be preserved; choose a different new category.');
            }
        }
        return $slug;
    }
}
