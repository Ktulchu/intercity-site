<?php
// Read-only inspection of existing public content; never writes to the shared DB.
require dirname(__DIR__).'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__).'/.env');
$db=Doctrine\DBAL\DriverManager::getConnection(['url'=>$_SERVER['DATABASE_URL']]);
$rows=$db->fetchAllAssociative("SELECT c.id,c.parent_id,c.status,c.name,c.image,c.seourl,t.*,a.url FROM category c LEFT JOIN content t ON t.category_id=c.id JOIN alias a ON a.node=c.id AND a.controller='category' WHERE a.url='/blog' OR a.url LIKE '/blog/%' ORDER BY c.sort_order,c.id DESC");
echo json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
