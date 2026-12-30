<?php
/** Read-only evidence for the explicitly authorized local integration exercise. */
require dirname(__DIR__).'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__).'/.env');
$url=$_SERVER['DATABASE_URL'];
if (parse_url($url,PHP_URL_HOST)!=='intercity44_mysql' || parse_url($url,PHP_URL_PATH)!=='/intercity44') { throw new RuntimeException('Only the named local CRM database is allowed.'); }
$db=Doctrine\DBAL\DriverManager::getConnection(['url'=>$url]);
if ($db->fetchOne('SELECT VERSION()')!=='8.0.46') { throw new RuntimeException('Unexpected local server.'); }
$mode=$argv[1]??'';
if ($mode==='prices') {
    $data=['prices'=>$db->fetchAllAssociative('SELECT id,city,price_type,price1,price2,price3,price4,date_start,date_end,status FROM price ORDER BY id'),
        'finance'=>$db->fetchAssociative('SELECT COUNT(*) AS records,MAX(payment_id) AS last_id,COALESCE(SUM(prihod),0) AS receipts,COALESCE(SUM(rashod),0) AS expenses FROM payments')];
} elseif ($mode==='booking' && ctype_digit($argv[2]??'')) {
    $row=$db->fetchAssociative('SELECT id,user_id,status,driver_id,city1,city2,datetime1,datetime2,datetime3,price_type,pasenger,price1,price2,payment,person,note FROM leeches WHERE id=?',[(int)$argv[2]]);
    if (!$row || !str_starts_with((string)$row['note'],'PUBLIC_SITE_LOCAL_QA_')) { throw new RuntimeException('Only the new labelled test booking may be inspected.'); }
    $cipher=new App\Service\PersonalDataCipher($_SERVER['PASSENGER_DATA_KEY']);
    $passengers=$db->fetchAllAssociative('SELECT user,user_id FROM pasengers WHERE id_leeches=? ORDER BY id',[$row['id']]);
    $row['passenger_count']=count($passengers);
    $row['encrypted_documents']=count(array_filter($passengers,fn($p)=>str_starts_with((string)$p['user_id'],'enc:v1:')));
    $row['test_document_readable']=$passengers && $cipher->decrypt($passengers[0]['user_id'])==='TEST ONLY - NOT A DOCUMENT';
    $data=$row;
} else { throw new RuntimeException('Unsupported read-only inspection.'); }
echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
