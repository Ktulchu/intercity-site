<?php
/** Run with tests/compose.crm.yaml: executes the real read-only CRM checkout. */
$loader=require dirname(__DIR__).'/vendor/autoload.php';

use App\Repository\BookingRepository;
use App\Repository\PublicCatalog;
use App\Security\LegacyUser;
use App\Service\IndividualBooking;
use App\Service\IndividualPricing;
use App\Service\IndividualTransferTime;
use App\Service\PersonalDataCipher;
use Doctrine\DBAL\DriverManager;

if (getenv('APP_ENV')!=='test' || parse_url(getenv('DATABASE_URL'),PHP_URL_PATH)!=='/site_qa' || parse_url(getenv('DATABASE_URL'),PHP_URL_HOST)!=='mysql') { throw new RuntimeException('Isolated site_qa only.'); }
$root=realpath(getenv('CRM_SOURCE_ROOT')?:'');
if (!$root || !is_file($root.'/src/Service/OrderService.php')) { throw new RuntimeException('Mount the actual CRM using tests/compose.crm.yaml; no copied or mocked oracle is accepted.'); }
$loader->addPsr4('App\\',$root.'/src');
foreach ([App\Service\OrderService::class,App\Repository\OrderEditRepository::class] as $class) {
    $file=(new ReflectionClass($class))->getFileName();
    if (!str_starts_with(realpath($file),$root.'/')) { throw new RuntimeException('Oracle must be loaded from the actual CRM.'); }
    echo basename($file).' sha256='.hash_file('sha256',$file)."\n";
}
$checks=0;
function same(mixed $actual,mixed $expected,string $message): void {
    global $checks;if ($actual!==$expected) { throw new RuntimeException($message.' actual='.json_encode($actual).' expected='.json_encode($expected)); }++$checks;
}
$db=DriverManager::getConnection(['url'=>getenv('DATABASE_URL')]);
same($db->fetchOne('SELECT DATABASE()'),'site_qa','isolated schema');
$crmRepo=new App\Repository\OrderEditRepository($db);
$crm=new App\Service\OrderService($crmRepo,new App\Service\OrderPaymentService($crmRepo),$db,new App\Service\Security\PersonalDataCipher(getenv('PASSENGER_DATA_KEY'),new Psr\Log\NullLogger()));
same(App\Service\MaxTransferLink::BOT_URL,(new ReflectionClass(App\Controller\Max\MaxQrPrintController::class))->getConstant('BOT_URL'),'MAX bot link matches actual read-only CRM');
same(App\Service\MaxTransferLink::QR_API_URL,(new ReflectionClass(App\Controller\Max\MaxQrPrintController::class))->getConstant('QR_API_URL'),'QR provider matches actual read-only CRM');
$site=new IndividualPricing($db);$times=new IndividualTransferTime();$repo=new BookingRepository($db);
$booking=new IndividualBooking($db,$site,$times,new PublicCatalog($db),$repo,new PersonalDataCipher(getenv('PASSENGER_DATA_KEY')),3);
$flight=(new DateTimeImmutable('+12 days',new DateTimeZone('Europe/Moscow')))->setTime(2,0);
$timestamp=$flight->getTimestamp();$text=$flight->format('Y-m-d\TH:i');
$partners=[new LegacyUser(10,'qa-partner','unused','TEST',10,10,'qa-partner@example.invalid','+70000000000',1),new LegacyUser(13,'qa-customer','unused','TEST',10,9,'qa-customer@example.invalid','+70000000000',2)];
$db->beginTransaction();
try {
    $untouched=$db->fetchAllAssociative('SELECT * FROM leeches WHERE id<=105 ORDER BY id');
    $payments=$db->fetchAllAssociative('SELECT * FROM payments ORDER BY payment_id');
    // Deliberately conflicting tiers, dates and status. Comparing amounts alone
    // would miss a wrong row selection when two tariffs happen to be equal.
    foreach ([[996,7,12100,17100,1],[996,1,12200,17200,1],[996,2,99900,99900,0],[2530,17,14100,19100,1]] as [$city,$tier,$car,$bus,$status]) {
        $db->insert('price',['city'=>$city,'price_type'=>$tier,'price2'=>$car,'price3'=>99999,'price4'=>$bus,'date_start'=>$timestamp-3600,'date_end'=>$timestamp+3600,'status'=>$status]);
    }
    foreach ([[996,1],[1,996],[2530,1],[1,2530],[2530,996]] as [$from,$to]) {
        $city=$from===1?$to:$from;
        foreach ([$timestamp-3600,$timestamp-3540,$timestamp,$timestamp+3540,$timestamp+3600] as $date) {
            same($site->findPriceForOrderDate($city,$date),$crmRepo->findPriceForOrderDate($city,$date),'identical tariff row including strict boundaries, status, tier and ID');
            foreach ([0,1,3,4,8,9,99,100] as $count) {
                foreach ([1,2,3,4,999] as $forgedType) {
                    $dateText=(new DateTimeImmutable('@'.$date))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d\TH:i');
                    $expected=$crm->calculateOrderFormPrice($dateText,$from,$to,'individual',$forgedType,$count);
                    try {$actual=$site->quote($from,$to,$count,$date);} catch (DomainException) {$actual=['error'=>'missing'];}
                    same(isset($actual['error']),isset($expected['error']),'matching missing-tariff result');
                    if (!isset($expected['error'])) {same($actual,$expected,'same actual CRM price1/price2/source_price_id');}
                }
            }
        }
    }
    // CRM accepts a zero-valued newest row rather than falling back to an older tariff.
    $db->insert('price',['city'=>996,'price_type'=>99,'price2'=>0,'price4'=>0,'date_start'=>$timestamp-60,'date_end'=>$timestamp+60,'status'=>1]);
    $zeroTariffId=(int)$db->lastInsertId();
    same($site->quote(996,1,3,$timestamp),$crm->calculateOrderFormPrice($text,996,1,'individual',3,3),'zero tariff matches CRM');
    $db->delete('price',['id'=>$zeroTariffId]);
    foreach ($partners as $user) {
        foreach ([1,3,4,8,9,99] as $count) {
            $input=['city1'=>'996','city2'=>'1','price_type'=>'3','pasenger'=>(string)$count,'flight_datetime'=>$text,'air'=>'QA123','adres1'=>'TEST FROM','adres2'=>'TEST TO','person'=>'TEST','phone'=>'+70000000000','email'=>'qa@example.invalid','policy'=>'1','passengers'=>array_fill(0,$count,['name'=>'TEST','passport'=>'TEST']),'services'=>[1=>'3']];
            // Compare the unchanged selector/amount rules using the SAME date input.
            // Native CRM still passes flight time; the workflow below proves the divergence.
            $departure=$flight->modify('-9 hours');
            $expected=$crm->calculateOrderFormPrice($departure->format('Y-m-d\TH:i'),996,1,'individual',3,$count);
            $prepared=$booking->prepare($input,$user)['values'];
            same([$prepared['price1'],$prepared['price2']],[$expected['price1'],$expected['price2']],'prepare ignores client type, user tier and company commission');
            same($prepared['price_type'],$count<=3?2:4,'server-derived class');
            $id=$booking->save($input,$user)['id'];$row=$crmRepo->findOrder($id);
            same([(int)$row['price1'],(int)$row['price2']],[$expected['price1'],$expected['price2']],'site save matches CRM selection for the same departure timestamp');
            if ($user?->legacyRole===10 && $count===3) {$workflowId=$id;}
        }
    }
    $data=$crm->getEditViewData($workflowId,20)['data'];
    $operator=$data+['passenger_name'=>array_column($data['passengers'],'name'),'passenger_passport'=>array_column($data['passengers'],'passport')];
    $operator['status']='5';
    same($crm->update($workflowId,$operator,20)['saved'],true,'actual CRM operator accepts website order');
    $accepted=$crmRepo->findOrder($workflowId);
    same((int)$accepted['status'],5,'accepted status persisted');
    same([(int)$accepted['price1'],(int)$accepted['price2']],[$site->quote(996,1,3,$timestamp-9*3600)['price1'],$site->quote(996,1,3,$timestamp-9*3600)['price2']],'acceptance preserves site total');
    $operator['pasenger']='4';$operator['passenger_name']=array_fill(0,4,'TEST');$operator['passenger_passport']=array_fill(0,4,'TEST');
    same($crm->update($workflowId,$operator,20)['saved'],true,'actual CRM recalculates after passenger threshold');
    $changed=$crmRepo->findOrder($workflowId);$quote=$crm->calculateOrderFormPrice($text,996,1,'individual',4,4);
    same([(int)$changed['price_type'],(int)$changed['price1'],(int)$changed['price2']],[4,$quote['price1'],$quote['price2']],'CRM subsequent recalculation still uses flight date');
    same([(int)$changed['price1'],$site->quote(996,1,4,$timestamp-9*3600)['price1']],[17200,16000],'documented intentional divergence: CRM reprice 17200, site departure price 16000');
    same($db->fetchAllAssociative('SELECT * FROM leeches WHERE id<=105 ORDER BY id'),$untouched,'existing orders not recalculated');
    same($db->fetchAllAssociative('SELECT * FROM payments ORDER BY payment_id'),$payments,'financial rows unchanged');
} finally {$db->rollBack();}
echo "Completed $checks comparisons against the actual CRM; all writes rolled back.\n";
