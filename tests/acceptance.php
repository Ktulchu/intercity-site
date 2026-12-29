<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\Repository\BookingRepository;
use App\Repository\PublicCatalog;
use App\Security\LegacyUser;
use App\Service\IndividualBooking;
use App\Service\IndividualPricing;
use App\Service\IndividualTransferTime;
use App\Service\PersonalDataCipher;
use App\Service\SubmissionRegistry;
use Doctrine\DBAL\DriverManager;

if (getenv('APP_ENV')!=='test' || parse_url(getenv('DATABASE_URL'),PHP_URL_PATH)!=='/site_qa') { throw new RuntimeException('Isolated test DB only.'); }
$db=DriverManager::getConnection(['url'=>getenv('DATABASE_URL')]);
$checks=0;
function check(bool $value,string $message): void { global $checks;if (!$value) { throw new RuntimeException('FAIL: '.$message); }++$checks;echo "PASS: $message\n"; }
function rejects(callable $fn,string $message): void { try {$fn();}catch (DomainException|Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e){check(true,$message);return;}throw new RuntimeException('FAIL: '.$message); }
check(str_starts_with($db->fetchOne('SELECT VERSION()'),'5.7.13'),'exact MySQL 5.7.13');
$catalog=new PublicCatalog($db);$repo=new BookingRepository($db);$pricing=new IndividualPricing($db);$times=new IndividualTransferTime();$cipher=new PersonalDataCipher(getenv('PASSENGER_DATA_KEY'));
$booking=new IndividualBooking($db,$pricing,$times,$catalog,$repo,$cipher,3);
$user=new LegacyUser(10,'qa-partner','unused','TEST',10,10,'qa-partner@example.invalid','+70000000000',1);
$flight=(new DateTimeImmutable('+5 days',new DateTimeZone('Europe/Moscow')))->setTime(12,0);
$f=$flight->format('Y-m-d\TH:i');
$out=$times->calculate(1,996,$f);check($out['out']===$flight->modify('+1 hour')->format('Y-m-d\TH:i') && $out['arrival']===$flight->modify('+7 hours')->format('Y-m-d\TH:i'),'CRM intervals from Moscow');
$out=$times->calculate(996,1,$f);check($out['out']===$flight->modify('-9 hours')->format('Y-m-d\TH:i') && $out['arrival']===$flight->modify('-3 hours')->format('Y-m-d\TH:i'),'CRM intervals to Moscow');
rejects(fn()=>$times->calculate(1,1,$f),'reject same-city time calculation');
foreach ([2=>[4,10000,9800],3=>[5,13000,12700],4=>[8,16000,15600]] as $type=>[$seats,$retail,$net]) {
 $quote=$pricing->quote(996,1,$type,$seats,$flight->getTimestamp(),1,10);check($quote['price1']===$retail&&$quote['price2']===$net,'vehicle '.$type.' capacity and confirmed company commission mapping');
 rejects(fn()=>$pricing->quote(996,1,$type,$seats+1,$flight->getTimestamp(),1,10),'vehicle '.$type.' capacity overflow');
}
rejects(fn()=>$pricing->quote(996,1,1,1,$flight->getTimestamp(),1,10),'no group price calculation');
rejects(fn()=>$pricing->quote(996,1,2,1,1600000000,1,10),'expired/missing tariff is not substituted');
$quote=$pricing->quote(996,1,2,1,$flight->getTimestamp(),2);check($quote['price1']===11000&&$quote['price2']===11000,'guest quote has no removed bank commission');
$plain='TEST DOCUMENT';$encrypted=$cipher->encrypt($plain);check(str_starts_with($encrypted,'enc:v1:')&&$cipher->decrypt($encrypted)===$plain&&$cipher->decrypt($plain)===$plain,'CRM-compatible encrypted and legacy passenger documents');
$input=['city1'=>'996','city2'=>'1','price_type'=>'2','pasenger'=>'1','flight_datetime'=>$f,'air'=>'QA123','adres1'=>'Тестовая улица 1','adres2'=>'Тестовая остановка','person'=>'TEST CONTACT','phone'=>'+70000000000','email'=>'guest@example.invalid','policy'=>'1','note'=>'TEST ONLY','services'=>[1=>'1'],'passengers'=>[['name'=>'TEST PASSENGER','passport'=>$plain,'phone'=>'','birthday'=>'2000-01-01']]];
$payments=$db->fetchAllAssociative('SELECT * FROM payments ORDER BY payment_id');
rejects(fn()=>$repo->owned(103,$user),'owner enforced in SQL');
foreach ([101,102,105] as $id) { check(!$repo->canChange($repo->owned($id,$user)),'historical/accepted/assigned record '.$id.' has no mutation'); }
$before=$db->fetchAssociative('SELECT * FROM leeches WHERE id=102');
rejects(fn()=>$booking->save($input,$user,null,102,$repo->version($repo->owned(102,$user))),'accepted order rejects edit');
check($before===$db->fetchAssociative('SELECT * FROM leeches WHERE id=102'),'accepted order unchanged');
$created=$booking->save($input,$user);$saved=$repo->owned($created['id'],$user);
check((int)$saved['status']===1&&(int)$saved['price1']===10000&&(int)$saved['price2']===9800,'site creates unaccepted individual request with server quote');
check(str_starts_with($repo->passengers($created['id'])[0]['user_id'],'enc:v1:'),'passenger document persisted encrypted');
$poison=$input;$poison['user_id']=11;$poison['status']=5;$poison['price1']=1;$poison['payment']=999;
$second=$booking->save($poison,$user);$saved=$repo->owned($second['id'],$user);
check((int)$saved['user_id']===10&&(int)$saved['status']===1&&(int)$saved['price1']===10000&&(int)$saved['payment']===0,'mass assignment cannot change owner/status/price/payment');
$old=$repo->owned(104,$user);$stale=$repo->version($old);$db->update('leeches',['note'=>'manager changed'],['id'=>104]);
rejects(fn()=>$booking->save($input,$user,null,104,$stale),'stale edit does not overwrite CRM update');
$current=$repo->owned(104,$user);$booking->save($input,$user,null,104,$repo->version($current));check((int)$repo->owned(104,$user)['status']===1,'unaccepted own order can be edited');
$guest=$booking->save($input,null);$order=$repo->guestOrder($guest['order_id'],[$guest['order_id']]);check((int)$order['status']===0&&(int)$order['total']===11000,'guest submit completes without online payment');
rejects(fn()=>$repo->owned($guest['id'],null,[]),'guest without capability cannot access booking');
check((int)$repo->owned($guest['id'],null,[$guest['order_id']])['id']===$guest['id'],'guest order capability is scoped');
$counts=[$db->fetchOne('SELECT COUNT(*) FROM leeches'),$db->fetchOne('SELECT COUNT(*) FROM pasengers')];
$invalid=$input;$invalid['email']='another@example.invalid';
rejects(fn()=>$booking->save($invalid,null,$guest['order_id']),'post-insert order conflict rejects transaction');
check($counts===[$db->fetchOne('SELECT COUNT(*) FROM leeches'),$db->fetchOne('SELECT COUNT(*) FROM pasengers')],'transaction rollback leaves no orphan booking or passengers');
$more=$booking->save($input,null,$guest['order_id']);$order=$repo->guestOrder($guest['order_id'],[$guest['order_id']]);check((int)$order['total']===22000&&count(explode(',',$order['bookings']))===2,'multiple individual positions in guest order');
$booking->cancel($more['id'],null,[$guest['order_id']]);check((int)$repo->guestOrder($guest['order_id'],[$guest['order_id']])['total']===11000,'guest cancellation updates own summary');
rejects(fn()=>$booking->cancel(101,$user,[]),'group historical cancellation blocked');
$booking->cancel($created['id'],$user,[]);check((int)$repo->owned($created['id'],$user)['status']===0&&count($repo->passengers($created['id']))===1,'cancellation is soft, passenger history preserved');
$registry=new SubmissionRegistry(dirname(__DIR__).'/var/test/submissions');$token=bin2hex(random_bytes(32));$calls=0;
$first=$registry->run('qa',$token,function()use(&$calls){++$calls;return ['id'=>123];});$repeat=$registry->run('qa',$token,function()use(&$calls){++$calls;return ['id'=>456];});check($calls===1&&$first['id']===$repeat['id'],'repeated submit does not repeat business operation');
$uncertainToken=bin2hex(random_bytes(32));
try { $registry->run('qa',$uncertainToken,fn()=>throw new RuntimeException('Deliberate unknown outcome.')); } catch (RuntimeException) {}
rejects(fn()=>$registry->run('qa',$uncertainToken,fn()=>['id'=>999]),'uncertain transaction outcome cannot be blindly replayed');
check($payments===$db->fetchAllAssociative('SELECT * FROM payments ORDER BY payment_id'),'financial records unchanged');
$clean=$catalog->html('<p>Информация</p><p><a href="/transfer/groupe">Групповой</a></p><script>alert(1)</script><a href="/guest/pay?id=1">Банк</a>');
check(!str_contains($clean,'script')&&!str_contains($clean,'groupe')&&!str_contains($clean,'/guest/pay'),'CMS content removes scripts and excluded links');
check(!$catalog->page('/raspisanie')&&!$catalog->page('/oplata'),'excluded CMS pages are not resolved');
echo "Completed $checks real MySQL assertions.\n";
