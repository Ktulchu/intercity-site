<?php
/** php tests/pricing_geography.php; no environment, network or existing database used. */
require dirname(__DIR__).'/vendor/autoload.php';

use App\Service\IndividualPricing;
use App\Service\TariffNotFound;
use Doctrine\DBAL\DriverManager;

$db=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
$db->executeStatement('CREATE TABLE price (id INTEGER PRIMARY KEY, city INT, price1 INT, price2 INT, price3 INT, price4 INT, price_type INT, status INT, date_start INT, date_end INT)');
$date=(new DateTimeImmutable('2026-06-15T12:00:00+03:00'))->getTimestamp();
$rows=require __DIR__.'/fixtures/geography_prices.php';
foreach ($rows as $row) { $db->insert('price',$row+['price_type'=>2,'status'=>1,'date_start'=>$date-86400,'date_end'=>$date+86400]); }
$pricing=new IndividualPricing($db);
$checks=0;
$same=static function(mixed $actual,mixed $expected,string $message) use (&$checks): void {
    if ($actual!==$expected) { throw new RuntimeException($message.' actual='.json_encode($actual).' expected='.json_encode($expected)); }
    ++$checks;
};
foreach ($rows as $row) {
    foreach ([[$row['city'],1],[1,$row['city']]] as [$from,$to]) {
        foreach ([1,3,4,8,99] as $passengers) {
            $amount=$row[$passengers<=3?'price2':'price4'];
            $same($pricing->quote($from,$to,$passengers,$date),['price1'=>$amount,'price2'=>$amount,'source_price_id'=>$row['id']],"city=$from->$to passengers=$passengers");
        }
    }
}
// Updating a city tariff changes only that city's quote: no inferred Kostroma delta.
$db->update('price',['price2'=>14567],['city'=>990]);
$same($pricing->quote(990,1,3,$date)['price1'],14567,'stored city price used verbatim');
$same($pricing->quote(1,990,3,$date)['price1'],14567,'reverse route uses the same city row');
$same($pricing->quote(997,1,3,$date)['price1'],13210,'other city unaffected');
// Current agreed selector: latest active row, strict date limits, any customer tier.
$db->insert('price',['id'=>5,'city'=>990,'price1'=>0,'price2'=>0,'price3'=>0,'price4'=>0,'price_type'=>1,'status'=>1,'date_start'=>$date-60,'date_end'=>$date+60]);
$same($pricing->quote(990,1,3,$date),['price1'=>0,'price2'=>0,'source_price_id'=>5],'zero city tariff is not replaced with base tariff');
$db->insert('price',['id'=>6,'city'=>990,'price1'=>1,'price2'=>1,'price3'=>1,'price4'=>1,'price_type'=>2,'status'=>0,'date_start'=>$date-60,'date_end'=>$date+60]);
$same($pricing->quote(990,1,4,$date)['source_price_id'],5,'inactive row ignored');
foreach ([[$date-86400,990],[$date+86400,990],[$date,991]] as [$timestamp,$city]) {
    try { $pricing->quote($city,1,3,$timestamp); throw new RuntimeException('Missing city/date tariff accepted'); }
    catch (TariffNotFound) { ++$checks; }
}
foreach ([[1,1],[0,990]] as [$from,$to]) {
    try { $pricing->quote($from,$to,3,$date); throw new RuntimeException('Invalid route accepted'); }
    catch (DomainException) { ++$checks; }
}
echo "PASS: $checks geography pricing checks (SQLite memory only)\n";
