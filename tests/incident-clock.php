<?php
declare(strict_types=1);

use DevDelivery\Store;
use DevDelivery\TrainReadiness;

require dirname(__DIR__).'/src/bootstrap.php';
$store=Store::connect();
if (!str_starts_with($store->one('SELECT DATABASE() AS db')['db'],'delivery_test_')) {throw new RuntimeException('Use a delivery_test_ database');}
$at=TrainReadiness::instant(['at'=>$argv[1]??''],'at');
$store->execute('UPDATE incident_test_clock SET tick=UNIX_TIMESTAMP(?) WHERE id=1',[$at]);
if (Store::connect()->one('SELECT UTC_TIMESTAMP() AS at')['at']!==$at) {throw new RuntimeException('Configure the isolated server connection clock');}
