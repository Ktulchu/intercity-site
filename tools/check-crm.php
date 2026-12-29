<?php
/** Read-only connection/schema preflight; never prints credentials or personal data. */
require dirname(__DIR__).'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__).'/.env');
$db=Doctrine\DBAL\DriverManager::getConnection(['url'=>$_SERVER['DATABASE_URL']]);
$required=['user','company','leeches','pasengers','orders','payments','cities','basstop','price','service','config','settings','category','alias','content','attire_booking'];
$tables=$db->fetchFirstColumn('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()');
$guest=(int)($_SERVER['BOOKING_GUEST_USER_ID']??3);
$result=['server_version'=>$db->fetchOne('SELECT VERSION()'),'missing_tables'=>array_values(array_diff($required,$tables)),
    'guest_system_account_valid'=>(bool)$db->fetchOne('SELECT 1 FROM `user` WHERE id=? AND role=9 AND status=10',[$guest]),
    'active_current_individual_tariffs'=>(int)$db->fetchOne('SELECT COUNT(*) FROM price WHERE status=1 AND date_start<? AND date_end>? AND (price2>0 OR price3>0 OR price4>0)',[time(),time()]),
    'public_pages'=>(int)$db->fetchOne("SELECT COUNT(*) FROM category c JOIN alias a ON a.node=c.id AND a.controller='category' WHERE c.status=1")];
$shortcodes=[];
foreach ($db->fetchFirstColumn('SELECT t.description FROM content t JOIN category c ON c.id=t.category_id WHERE c.status=1') as $html) {
    preg_match_all('/\[([a-zA-Z]+)\]/',(string)$html,$matches);
    foreach ($matches[1] as $name) { $shortcodes[$name]=($shortcodes[$name]??0)+1; }
}
$result['public_shortcode_usage']=$shortcodes;
$result['public_urls']=array_column((new App\Repository\PublicCatalog($db))->allPages(),'url');
$insertColumns=[
 'leeches'=>['city1','city2','datetime1','datetime2','datetime3','pasenger','price_type','price1','price2','service','note','adres1','adres2','air','person','phone','dop_phone','user_id','status','date_added','date_modyficle','user_modyficle','paymentTypeId'],
 'pasengers'=>['id_leeches','user','user_id','phone','birthday'],
 'orders'=>['email','phone','bookings','total','status','dateadded'],
 'user'=>['username','email','phone','name','auth_key','password_hash','verification_token','status','role','price_type','created_at','updated_at'],
 'company'=>['user_id','name','inn','ogrn']
];
$result['missing_required_insert_columns']=[];
foreach ($insertColumns as $table=>$provided) {
    $requiredColumns=$db->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND is_nullable='NO' AND column_default IS NULL AND extra NOT LIKE '%auto_increment%'",[$table]);
    if ($missing=array_values(array_diff($requiredColumns,$provided))) { $result['missing_required_insert_columns'][$table]=$missing; }
}
echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
exit($result['missing_tables'] || $result['missing_required_insert_columns']?1:0);
