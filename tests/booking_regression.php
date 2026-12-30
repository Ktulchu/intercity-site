<?php
require dirname(__DIR__).'/vendor/autoload.php';

use App\Repository\BookingRepository;
use App\Repository\PublicCatalog;
use App\Security\LegacyUser;
use App\Service\IndividualBooking;
use App\Service\IndividualPricing;
use App\Service\IndividualTransferTime;
use App\Service\PersonalDataCipher;
use Doctrine\DBAL\DriverManager;

if (getenv('APP_ENV')!=='test' || parse_url(getenv('DATABASE_URL'),PHP_URL_PATH)!=='/site_qa' || parse_url(getenv('DATABASE_URL'),PHP_URL_HOST)!=='mysql') { throw new RuntimeException('Isolated test DB only.'); }
$checks=0;
function verify(bool $condition,string $message): void { global $checks;if (!$condition) { throw new RuntimeException($message); }++$checks;echo "PASS: $message\n"; }
function reject(callable $fn,string $message): void {try {$fn();} catch (DomainException) {verify(true,$message);return;}throw new RuntimeException($message);}
$db=DriverManager::getConnection(['url'=>getenv('DATABASE_URL')]);
$times=new IndividualTransferTime();$pricing=new IndividualPricing($db);$repo=new BookingRepository($db);
$booking=new IndividualBooking($db,$pricing,$times,new PublicCatalog($db),$repo,new PersonalDataCipher(getenv('PASSENGER_DATA_KEY')),3);
$user=new LegacyUser(10,'qa-partner','unused','TEST',10,10,'qa-partner@example.invalid','+70000000000',1);
date_default_timezone_set('Pacific/Honolulu');
foreach ([
    [996,1,'2027-01-01T02:00','2026-12-31T17:00','2026-12-31T23:00'],
    [1,996,'2027-01-31T23:30','2027-02-01T00:30','2027-02-01T06:30'],
    [1,996,'2028-02-29T23:30','2028-03-01T00:30','2028-03-01T06:30'],
] as [$from,$to,$flight,$out,$arrival]) {
    verify($times->calculate($from,$to,$flight)===['out'=>$out,'arrival'=>$arrival],'CRM time intervals across calendar boundaries '.$flight);
}
verify(IndividualTransferTime::parse('2027-01-01T02:00')->getOffset()===10800,'Moscow timezone independent of PHP default');
foreach (['2027-02-30T00:00','2027-01-01T24:00','2027-01-01T02:00Z',''] as $date) {reject(fn()=>$times->calculate(996,1,$date),'invalid/ambiguous flight rejected '.$date);}
reject(fn()=>$times->calculate(2530,1,'2027-01-01T02:00'),'manual city rejected by time API service');
reject(fn()=>$times->calculate(996,996,'2027-01-01T02:00'),'identical cities rejected');
$flight=(new DateTimeImmutable('+10 days',new DateTimeZone('Europe/Moscow')))->setTime(2,0);
$input=['city1'=>'996','city2'=>'1','price_type'=>'2','pasenger'=>'1','flight_datetime'=>$flight->format('Y-m-d\TH:i'),'air'=>'QA123','adres1'=>'TEST FROM','adres2'=>'TEST TO','person'=>'TEST','phone'=>'+70000000000','email'=>'qa@example.invalid','policy'=>'1','passengers'=>[['name'=>'TEST','passport'=>'TEST']],'out'=>'invalid client value','arrival'=>'2000-01-01T00:00','price1'=>'1'];
reject(fn()=>$booking->prepare(array_replace($input,['flight_datetime'=>'2000-01-01T12:00']),$user),'server still rejects a past flight without JavaScript');
$nearFlight=(new DateTimeImmutable('+2 hours',new DateTimeZone('Europe/Moscow')))->format('Y-m-d\TH:i');
reject(fn()=>$booking->prepare(array_replace($input,['flight_datetime'=>$nearFlight]),$user),'server still rejects calculated departure in the past');
$db->beginTransaction();
try {
    $prepared=$booking->prepare($input,$user)['values'];
    verify($prepared['datetime1']===$flight->modify('-9 hours')->getTimestamp() && $prepared['datetime2']===$flight->modify('-3 hours')->getTimestamp(),'server ignores forged, missing or unfinished client time');
    $created=$booking->save($input,$user,null,null,'',['price1'=>11000,'price2'=>11000]);
    $saved=$repo->owned($created['id'],$user);
    verify((int)$saved['datetime1']===$prepared['datetime1'] && (int)$saved['price1']===11000,'create persists server time and quote');
    $reverse=array_replace($input,['city1'=>'1','city2'=>'996','price_type'=>'3','pasenger'=>'4','passengers'=>array_fill(0,4,['name'=>'TEST','passport'=>'TEST'])]);
    $booking->save($reverse,$user,null,$created['id'],$repo->version($saved),['price1'=>16000,'price2'=>16000]);
    $saved=$repo->owned($created['id'],$user);
    verify((int)$saved['datetime1']===$flight->modify('+1 hour')->getTimestamp() && (int)$saved['datetime2']===$flight->modify('+7 hours')->getTimestamp() && (int)$saved['price1']===16000 && (int)$saved['price_type']===4,'edit recalculates reverse direction, vehicle and price');
    $service=$booking->prepare($input+['services'=>[1=>'3']],$user)['values'];
    verify($service['price1']===$prepared['price1'] && unserialize($service['service'])===['Детское кресло'=>3],'additional services are stored without unconfigured surcharge, as in CRM');
    $db->insert('price',['city'=>2530,'price_type'=>1,'price2'=>12000,'price3'=>14000,'price4'=>17000,'date_start'=>1700000000,'date_end'=>2000000000,'status'=>1]);
    $manual=array_replace($input,['city1'=>'2530','out'=>$flight->modify('-8 hours')->format('Y-m-d\TH:i'),'arrival'=>$flight->modify('-2 hours')->format('Y-m-d\TH:i')]);
    $manualValues=$booking->prepare($manual,$user)['values'];
    verify($manualValues['datetime1']===$flight->modify('-8 hours')->getTimestamp() && $manualValues['price1']===12000,'manual route retains submitted time and its own tariff');
    foreach ([['out'=>''],['arrival'=>$manual['out']],['out'=>'2000-01-01T00:00'],['city1'=>'999999']] as $invalid) {reject(fn()=>$booking->prepare(array_replace($manual,$invalid),$user),'invalid manual route/time rejected '.json_encode($invalid));}
    foreach ([1=>11000,3=>11000,4=>16000,8=>16000,99=>16000] as $count=>$retail) {
        foreach ([[996,1],[1,996]] as [$from,$to]) {
            $q=$pricing->quote($from,$to,$count,$flight->getTimestamp());
            verify($q['price1']===$retail && $q['price2']===$retail,'CRM passenger class, direction and no commission '.$count.'/'.$from);
        }
    }
    $start=$flight->getTimestamp()+86400;$end=$start+86400;
    $db->insert('price',['city'=>996,'price_type'=>1,'price2'=>15000,'price3'=>18000,'price4'=>21000,'date_start'=>$start,'date_end'=>$end,'status'=>1]);
    verify($pricing->quote(996,1,1,$start)['price1']===11000 && $pricing->quote(996,1,1,$start+60)['price1']===15000 && $pricing->quote(996,1,1,$end)['price1']===11000,'tariff date uses strict CRM boundaries and newest matching row');
    $changed=array_replace($input,['flight_datetime'=>$flight->modify('+1 day +9 hours +1 minute')->format('Y-m-d\TH:i')]);
    $before=$db->fetchOne('SELECT COUNT(*) FROM leeches');
    reject(fn()=>$booking->save($changed,$user,null,null,'',['price1'=>11000,'price2'=>11000]),'price changed after review cannot be silently saved');
    verify($db->fetchOne('SELECT COUNT(*) FROM leeches')===$before,'quote mismatch creates no booking');
    // Only the departure falls inside this short tariff; the flight is on another day.
    $db->executeStatement('UPDATE price SET status=0 WHERE city=996');
    foreach ([[996,1,$flight],[1,996,$flight->setTime(23,30)]] as [$from,$to,$air]) {
        $out=IndividualTransferTime::parse($times->calculate($from,$to,$air->format('Y-m-d\TH:i'))['out']);
        $departure=$out->getTimestamp();
        $db->insert('price',['city'=>996,'price_type'=>99,'price2'=>12345,'price4'=>23456,'date_start'=>$departure-60,'date_end'=>$departure+60,'status'=>1]);
        $tariffId=(int)$db->lastInsertId();
        $case=array_replace($input,['city1'=>(string)$from,'city2'=>(string)$to,'flight_datetime'=>$air->format('Y-m-d\TH:i')]);
        verify($out->format('Y-m-d')!==$air->format('Y-m-d'),'departure crosses midnight direction '.$from);
        verify($booking->prepare($case,$user)['values']['price1']===12345,'prepare selects departure-only tariff direction '.$from);
        $id=$booking->save($case,$user)['id'];
        verify((int)$repo->owned($id,$user)['price1']===12345,'create selects departure-only tariff direction '.$from);
        reject(fn()=>$pricing->quote($from,$to,1,$air->getTimestamp()),'flight-date tariff is absent direction '.$from);
        foreach ([-60,60] as $shift) {
            $boundary=array_replace($case,['flight_datetime'=>$air->modify(($shift>0?'+':'').$shift.' seconds')->format('Y-m-d\TH:i')]);
            reject(fn()=>$booking->prepare($boundary,$user),'strict departure tariff boundary '.$from.'/'.$shift);
        }
        $db->update('price',['date_start'=>$air->getTimestamp()-60,'date_end'=>$air->getTimestamp()+60],['id'=>$tariffId]);
        verify($pricing->quote($from,$to,1,$air->getTimestamp())['price1']===12345,'flight-only tariff exists direction '.$from);
        try {$booking->save($case,$user);throw new RuntimeException('missing tariff accepted');}
        catch (App\Service\TariffNotFound) {verify(true,'confirmed missing departure tariff blocks save direction '.$from);}
        $existing=$repo->owned($id,$user);
        reject(fn()=>$booking->save($case,$user,null,$id,$repo->version($existing)),'missing departure tariff blocks edit direction '.$from);
        verify($repo->owned($id,$user)===$existing,'failed edit preserves saved booking direction '.$from);
        $db->delete('price',['id'=>$tariffId]);
    }
} finally {$db->rollBack();}
echo "Completed $checks booking regressions (all test writes rolled back).\n";
