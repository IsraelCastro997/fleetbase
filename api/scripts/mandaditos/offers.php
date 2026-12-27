<?php

use Fleetbase\FleetOps\Models\Driver;

$skipRaces=true;
require __DIR__.'/concurrency.php';
resetDrivers(); $active=fixture(); $offer=fixture();
$driver=$drivers[0];
$offer->forceFill(['adhoc'=>true])->saveQuietly();
$driver->forceFill(['location'=>$offer->payload->pickup->location])->saveQuietly();
$job=job($offer,$driver);
$job['path']='/v1/orders?nearby='.$driver->public_id.'&adhoc=1&unassigned=1&dispatched=1&limit=-1';
$job['method']='GET'; $job['body']=[];
$cases=[];
$visible=function (string $label,bool $expected,array $changes=[]) use ($job,$offer,&$cases) {
    $result=race([array_replace($job,$changes)])[0];
    check($result['status']===200,$label.' query failed: '.json_encode($result));
    $found=str_contains($result['body'],$offer->public_id);
    check($found===$expected,$label.' unexpected offer visibility');
    $cases[$label]=['result'=>'PASS','visible'=>$found];
};
$visible('available',true);
$visible('unapproved',false,['approval_exclude'=>$driver->uuid]);
Driver::withoutGlobalScopes()->whereKey($driver->uuid)->update(['online'=>0]);
$visible('offline',false);
Driver::withoutGlobalScopes()->whereKey($driver->uuid)->update(['online'=>1,'status'=>'blocked']);
$visible('blocked',false);
Driver::withoutGlobalScopes()->whereKey($driver->uuid)->update(['status'=>'available']);
check(race([job($active,$driver)])[0]['status']===200,'Failed to start busy fixture');
$visible('busy',false);
$cancel=job($active,$driver,true); $cancel['path']='/int/v1/orders/cancel';
$cancel['body']=['order'=>$active->uuid,'reason'=>'F011 fixture cancellation'];
$cancellation=race([$cancel])[0];
check($cancellation['status']===200,'Failed to cancel active fixture: '.json_encode($cancellation));
check($driver->fresh()->current_job_uuid===null,'Cancel did not release current job');
$visible('after_cancel',true);
file_put_contents($testRoot.'/offers-results.json',json_encode($cases,JSON_PRETTY_PRINT));
echo 'Offer eligibility PASS: '.count($cases).' checks',PHP_EOL;
