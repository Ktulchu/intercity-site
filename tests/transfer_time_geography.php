<?php
require dirname(__DIR__).'/vendor/autoload.php';

use App\Service\IndividualTransferTime;

$times=new IndividualTransferTime();
$cases=json_decode(file_get_contents(__DIR__.'/fixtures/individual_transfer_times.json'),true,512,JSON_THROW_ON_ERROR);
$checks=0;
foreach ($cases as $case) {
    $result=$times->calculate($case['city1'],$case['city2'],$case['flight']);
    if ($result!==['out'=>$case['out'],'arrival'=>$case['arrival']]) { throw new RuntimeException(json_encode([$case,$result])); }
    ++$checks;
}
foreach ([[990,997],[996,2530],[1,1],[991,1],[0,1]] as [$from,$to]) {
    if (IndividualTransferTime::isAutomatic($from,$to)) { throw new RuntimeException('Unsupported route marked automatic'); }
    ++$checks;
}
foreach (['2027-02-29T12:00','2027-01-01T24:00','2027-01-01T12:00Z',''] as $date) {
    try { $times->calculate(990,1,$date); throw new RuntimeException('Invalid flight accepted'); }
    catch (DomainException) { ++$checks; }
}
echo "PASS: $checks transfer time checks for four cities, both directions, year/month/leap boundaries\n";
