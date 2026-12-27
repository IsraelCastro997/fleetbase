<?php

use Fleetbase\FleetOps\Models\Order;

$skipRaces=true;
require __DIR__.'/concurrency.php';
$cases=[];
resetDrivers(); $one=fixture(); $two=fixture();
$accept=race([job($one,$drivers[0])])[0];
check($accept['status']===200,'Busy fixture failed');
$edit=job($two,$drivers[0],true);
$edit['path']='/int/v1/orders/'.$two->uuid;
$edit['method']='PUT';
$edit['body']=['order'=>['driver_assigned_uuid'=>$drivers[0]->uuid,'driver_assigned'=>$drivers[0]->uuid]];
$result=race([$edit])[0];
check($result['status']===409,'Generic update did not reject occupied driver: '.json_encode($result));
check($two->fresh()->driver_assigned_uuid===null,'Generic update left partial assignment');
$cases['admin_update_busy']=snapshot([$one,$two],[$result]);
$edit['body']=['order'=>['internal_id'=>'F011-HTTP-EDIT-'.bin2hex(random_bytes(4))]];
$result=race([$edit])[0];
check($result['status']===200,'Generic edit failed: '.json_encode($result));
check($two->fresh()->internal_id===$edit['body']['order']['internal_id'],'Edit not persisted');
$cases['admin_edit']=snapshot([$two],[$result]);
$create=job($two,$drivers[0],true);
$create['path']='/int/v1/orders'; $create['method']='POST';
$marker='F011-HTTP-CREATE-'.bin2hex(random_bytes(4));
$create['body']=['order'=>['type'=>'mandaditos','order_config_uuid'=>$two->order_config_uuid,
    'payload_uuid'=>$two->payload_uuid,'internal_id'=>$marker,'driver_assigned_uuid'=>$drivers[0]->uuid,
    'driver'=>$drivers[0]->uuid]];
$result=race([$create])[0];
check($result['status']===409,'Create with occupied driver not rejected: '.json_encode($result));
check(!Order::withoutGlobalScopes()->where('internal_id',$marker)->exists(),'Rejected create left an order');
$cases['admin_create_busy']=['result'=>'PASS','status'=>$result['status']];
$iterations=20;
foreach (['edit','create'] as $kind) {
    $runs=[];
    for ($attempt=0;$attempt<$iterations;$attempt++) {
        resetDrivers(); $one=fixture(); $two=fixture();
        $adminJob=job($two,$drivers[0],true);
        if ($kind==='edit') {
            $adminJob['path']='/int/v1/orders/'.$two->uuid;
            $adminJob['method']='PUT';
            $adminJob['body']=['order'=>['driver_assigned_uuid'=>$drivers[0]->uuid,'driver_assigned'=>$drivers[0]->uuid]];
        } else {
            $marker='F011-RACE-CREATE-'.bin2hex(random_bytes(5));
            $adminJob['path']='/int/v1/orders'; $adminJob['method']='POST';
            $adminJob['body']=['order'=>['type'=>'mandaditos','order_config_uuid'=>$two->order_config_uuid,
                'payload_uuid'=>$two->payload_uuid,'internal_id'=>$marker,'driver_assigned_uuid'=>$drivers[0]->uuid,'driver'=>$drivers[0]->uuid]];
        }
        $responses=race([$adminJob,job($one,$drivers[0])]);
        $statuses=array_column($responses,'status'); sort($statuses);
        check($statuses===[200,409] || $statuses===[201,409],$kind.' race failed: '.json_encode($responses));
        $orders=[$one,$two];
        if ($kind==='create') {
            $created=Order::withoutGlobalScopes()->where('internal_id',$marker)->first();
            check(($responses[0]['status']<300)===(bool)$created,'Create race partial persistence');
            if ($created) { $orders[]=$created; }
        }
        $runs[]=snapshot($orders,$responses);
    }
    $cases['race_'.$kind]=$runs;
    echo 'Admin '.$kind.' race PASS x'.$iterations,PHP_EOL;
}
file_put_contents($testRoot.'/admin-writes-results.json',json_encode($cases,JSON_PRETTY_PRINT));
echo 'Admin writes PASS: '.count($cases).' checks',PHP_EOL;
