<?php
/**
 * Optional source comparison. Set LEGACY_SOURCE_ROOT and CRM_SOURCE_ROOT to actual
 * read-only checkouts; legacy vendor must be installed. No application .env/config
 * is loaded. Uses a new temporary SQLite file, removed in finally.
 * PRICING_TARIFFS_FILE optionally supplies a read-only JSON export of price rows.
 */
define('YII_ENABLE_ERROR_HANDLER',false);
// Old Yii DateValidator emits PHP 8.3 warnings for valid dates. Keep them out of
// session headers; this compatibility setting applies only to this legacy probe.
ini_set('display_errors','stderr');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
$legacyDateWarnings=0;
set_error_handler(static function(int $severity,string $message,string $source) use (&$legacyDateWarnings): bool {
    if ($severity===E_WARNING && str_ends_with($source,'/yiisoft/yii2/validators/DateValidator.php') && $message==='Trying to access array offset on false') { ++$legacyDateWarnings; return true; }
    return false;
});
$loader=require dirname(__DIR__).'/vendor/autoload.php';
$legacy=realpath(getenv('LEGACY_SOURCE_ROOT')?:'');
$crm=realpath(getenv('CRM_SOURCE_ROOT')?:'');
if (!$legacy || !$crm || !is_file($legacy.'/vendor/yiisoft/yii2/Yii.php') || !is_file($crm.'/src/Service/OrderService.php')) {
    throw new RuntimeException('Mount actual legacy (with vendor) and CRM source read-only.');
}
$loader->addPsr4('App\\',$crm.'/src');
require $legacy.'/vendor/autoload.php';
require $legacy.'/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@common',$legacy.'/common');
Yii::setAlias('@frontend',$legacy.'/frontend');
date_default_timezone_set('Europe/Moscow');
$file=tempnam(sys_get_temp_dir(),'geography-pricing-');
$checks=0;
$same=static function(mixed $actual,mixed $expected,string $message) use (&$checks): void {
    if ($actual!==$expected) { throw new RuntimeException($message.' actual='.json_encode($actual).' expected='.json_encode($expected)); }
    ++$checks;
};
try {
    $app=new yii\web\Application(['id'=>'geography-source-test','timeZone'=>'Europe/Moscow','basePath'=>sys_get_temp_dir(),'runtimePath'=>sys_get_temp_dir(),
        'vendorPath'=>$legacy.'/vendor','components'=>[
            'db'=>['class'=>yii\db\Connection::class,'dsn'=>'sqlite:'.$file],
            'request'=>['cookieValidationKey'=>'test-only','scriptFile'=>__FILE__,'scriptUrl'=>'/index.php'],
            'user'=>['identityClass'=>common\models\User::class,'enableSession'=>false],
            'session'=>['class'=>yii\web\Session::class,'savePath'=>sys_get_temp_dir()],
        ]]);
    $db=Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>$file]);
    foreach ([
        'price'=>'id INTEGER PRIMARY KEY,city INT,price_type INT,price1 INT,price2 INT,price3 INT,price4 INT,date_start INT,date_end INT,status INT',
        'user'=>'id INTEGER PRIMARY KEY,name TEXT,status INT,role INT,price_type INT',
        'company'=>'id INTEGER PRIMARY KEY,user_id INT,date_dogovor INT DEFAULT 0,price1 INT,price2 INT,price3 INT,price4 INT',
        'leeches'=>'id INTEGER PRIMARY KEY,user_id INT,driver_id INT,city1 INT,city2 INT,datetime1 INT,datetime2 INT,datetime3 INT,datetime4 TEXT,adres1 TEXT,adres2 TEXT,person TEXT,phone TEXT,dop_phone TEXT,tgram INT,sms_id TEXT,pasenger INT,kinder INT,price1 INT,price2 INT,payment INT,payment_type TEXT,paymentTypeId INT,note TEXT,service TEXT,air TEXT,price_type INT,user_modyficle INT,date_modyficle INT,date_added INT,status INT',
        'pasengers'=>'id INTEGER PRIMARY KEY,id_leeches INT,user TEXT,user_id TEXT,phone TEXT,birthday INT',
    ] as $table=>$columns) { $db->executeStatement('CREATE TABLE "'.$table.'" ('.$columns.')'); }
    $export=getenv('PRICING_TARIFFS_FILE');
    $flight=$export ? new DateTimeImmutable('2026-06-15 12:00') : (new DateTimeImmutable('+14 days'))->setTime(12,0);
    $timestamp=$flight->getTimestamp();
    $flightText=$flight->format('Y-m-d\TH:i');
    $dateText=$flight->format('d.m.Y');
    $outText=$dateText.' 09:00';
    $arrivalText=$dateText.' 15:00';
    $rows=$export ? json_decode(file_get_contents($export),true,512,JSON_THROW_ON_ERROR) : require __DIR__.'/fixtures/geography_prices.php';
    $allowed=array_flip(['id','city','price_type','price1','price2','price3','price4','date_start','date_end','status']);
    foreach ($rows as $row) { $db->insert('price',array_intersect_key($row,$allowed)+['price_type'=>2,'status'=>1,'date_start'=>$timestamp-86400,'date_end'=>$timestamp+86400]); }
    $db->insert('user',['id'=>20,'status'=>10,'role'=>10,'price_type'=>2,'name'=>'TEST']);
    $db->insert('company',['id'=>1,'user_id'=>20,'price1'=>0,'price2'=>0,'price3'=>0,'price4'=>0]);
    $db->executeStatement('CREATE TABLE cities (id_city INT PRIMARY KEY,city_name_ru TEXT,status INT,city_order INT)');
    foreach ([1,990,996,997,2530] as $city) { $db->insert('cities',['id_city'=>$city,'city_name_ru'=>'TEST','status'=>1,'city_order'=>$city]); }
    $db->executeStatement('CREATE TABLE service (id INT,name TEXT,status INT)');
    $db->executeStatement('CREATE TABLE payment_types (id INT,status INT)');
    $db->insert('payment_types',['id'=>1,'status'=>10]);
    $app->user->setIdentity(common\models\User::findOne(20));
    $app->controller=new yii\web\Controller('transfer',$app);
    $app->controller->action=new yii\base\Action('create',$app->controller);
    $app->session->open();
    $site=new App\Service\IndividualPricing($db);
    $user=new App\Security\LegacyUser(20,'test','unused','TEST',10,10,'test@example.invalid','+70000000000',2);
    $booking=new App\Service\IndividualBooking($db,$site,new App\Service\IndividualTransferTime(),new App\Repository\PublicCatalog($db),new App\Repository\BookingRepository($db),new App\Service\PersonalDataCipher(base64_encode(str_repeat('t',32))),3);
    $repo=new App\Repository\OrderEditRepository($db);
    $service=new App\Service\OrderService($repo,new App\Service\OrderPaymentService($repo),$db,new App\Service\Security\PersonalDataCipher(base64_encode(str_repeat('t',32)),new Psr\Log\NullLogger()));
    foreach ([frontend\models\Mashin::class,App\Service\OrderService::class,App\Service\IndividualPricing::class] as $class) {
        $source=(new ReflectionClass($class))->getFileName();
        $root=$class===frontend\models\Mashin::class?$legacy:($class===App\Service\OrderService::class?$crm:dirname(__DIR__));
        $same(str_starts_with(realpath($source),$root.DIRECTORY_SEPARATOR),true,'loaded real source: '.$class);
        echo $class.' sha256='.hash_file('sha256',$source)."\n";
    }
    foreach ([990,996,997,2530] as $city) {
        foreach ([[$city,1],[1,$city]] as [$from,$to]) {
            foreach ([1,3,4,8] as $passengers) {
                $type=$passengers<=3?2:4;
                foreach (['аэр. Внуково','аэр. Жуковский'] as $airport) {
                    $model=new frontend\models\Mashin(['city1'=>$from,'city2'=>$to,'pasenger'=>$passengers,'price_type'=>$type,'status'=>5,
                        'dt1'=>$dateText,'dt2'=>'12:00','out'=>$outText,'from'=>$arrivalText,
                        'adres1'=>$from===1?$airport:'TEST','adres2'=>$to===1?$airport:'TEST','person'=>'TEST','phone'=>'+70000000000','air'=>'QA',
                        'service'=>[],'user'=>array_fill(0,$passengers,'TEST'),'passport'=>array_fill(0,$passengers,'TEST'),
                        'user_phone'=>array_fill(0,$passengers,''),'birthday'=>array_fill(0,$passengers,'01.01.1990')]);
                    $same($model->saveAll(),true,'actual legacy saveAll: '.json_encode($model->getErrors()));
                    $saved=$db->fetchAssociative('SELECT price1,price2 FROM leeches WHERE id=?',[$model->id]);
                    $actual=$site->quote($from,$to,$passengers,$timestamp);
                    $other=$service->calculateOrderFormPrice($flightText,$from,$to,'individual',$type,$passengers,$model->adres1,$model->adres2);
                    $amounts=[(int)$saved['price1'],(int)$saved['price2']];
                    $same([$actual['price1'],$actual['price2']],$amounts,'site vs real legacy saved result');
                    $same([$other['price1'],$other['price2']],$amounts,'CRM vs real legacy saved result');
                    $created=$service->create(['user_id'=>'20','transfer_format'=>'individual','city1'=>(string)$from,'city2'=>(string)$to,
                        'pasenger'=>(string)$passengers,'price_type'=>(string)$type,'flight_datetime'=>$flightText,'out'=>$outText,'from'=>$arrivalText,
                        'adres1'=>$model->adres1,'adres2'=>$model->adres2,'person'=>'TEST','phone'=>'+70000000000','air'=>'QA','price1'=>'1','price2'=>'1',
                        'passenger_name'=>array_fill(0,$passengers,'TEST'),'passenger_passport'=>array_fill(0,$passengers,'TEST')],20);
                    $same($created['saved'],true,'actual CRM create: '.json_encode($created['errors']));
                    $crmSaved=$repo->findOrder($created['id']);
                    $same([(int)$crmSaved['price1'],(int)$crmSaved['price2']],$amounts,'CRM persisted result');
                    $expectedTimes=(new App\Service\IndividualTransferTime())->calculate($from,$to,$flightText);
                    $expectedTimestamps=[App\Service\IndividualTransferTime::parse($expectedTimes['out'])->getTimestamp(),App\Service\IndividualTransferTime::parse($expectedTimes['arrival'])->getTimestamp()];
                    $same([(int)$crmSaved['datetime1'],(int)$crmSaved['datetime2']],$expectedTimestamps,'CRM saved time matches website server policy');
                    // Website rejects past bookings. Historical exported tariffs exercise
                    // its quote only; future synthetic tariffs also exercise the real save().
                    if (!$export) {
                        $siteSaved=$booking->save(['city1'=>(string)$from,'city2'=>(string)$to,'pasenger'=>(string)$passengers,
                            'flight_datetime'=>$flightText,'out'=>$flight->setTime(9,0)->format('Y-m-d\TH:i'),'arrival'=>$flight->setTime(15,0)->format('Y-m-d\TH:i'),
                            'adres1'=>$model->adres1,'adres2'=>$model->adres2,'person'=>'TEST','phone'=>'+70000000000','air'=>'QA','policy'=>'1',
                            'passengers'=>array_fill(0,$passengers,['name'=>'TEST','passport'=>'TEST'])],$user);
                        $siteRow=$repo->findOrder($siteSaved['id']);
                        $same([(int)$siteRow['price1'],(int)$siteRow['price2']],$amounts,'website persisted result');
                        $same([(int)$siteRow['datetime1'],(int)$siteRow['datetime2']],$expectedTimestamps,'website saved automatic times despite manual client input');
                    }
                    echo "$from->$to passengers=$passengers airport=$airport legacy={$amounts[0]}/{$amounts[1]} site={$actual['price1']}/{$actual['price2']} crm={$other['price1']}/{$other['price2']}\n";
                }
            }
        }
    }
    if ($legacyDateWarnings) { fwrite(STDERR,"Legacy Yii/PHP 8 date-validator compatibility warnings: $legacyDateWarnings (no legacy code changed).\n"); }
    echo "PASS: $checks source comparison checks; zero commission, category 2, same tariff interval, explicit legacy vehicle 2/4. This does not assert parity of excluded business rules.\n";
} finally {
    if (isset($app)) { $app->session->close(); $app->db->close(); }
    if (isset($db)) { $db->close(); }
    if (is_file($file)) { unlink($file); }
    restore_error_handler();
}
