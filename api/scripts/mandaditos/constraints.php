<?php

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Facades\DB;

$skipRaces=true;
require __DIR__.'/concurrency.php';
resetDrivers(); $one=fixture(); $two=fixture();
$cases=[];
try {
    DB::table('orders')->where('uuid',$one->uuid)->update(['status'=>null,'driver_assigned_uuid'=>$drivers[0]->uuid]);
    try {
        DB::table('orders')->where('uuid',$two->uuid)->update(['status'=>null,'driver_assigned_uuid'=>$drivers[0]->uuid]);
        throw new RuntimeException('NULL status bypassed active driver uniqueness');
    } catch (Illuminate\Database\QueryException $e) {
        check((int)($e->errorInfo[1]??0)===1062,'Unexpected SQL failure');
        $cases['null_status_unique']=['result'=>'PASS','mysql_error'=>1062];
    }
    check(Order::withoutGlobalScopes()->whereKey($two->uuid)->value('driver_assigned_uuid')===null,'Partial duplicate assignment');
    resetDrivers(); $order=fixture();
    $user=$drivers[0]->user; $priorStatus=$user->status;
    try {
        DB::table('users')->where('uuid',$user->uuid)->update(['status'=>'inactive']);
        $result=race([job($order,$drivers[0])])[0];
        check(in_array($result['status'],[403,409],true),'Inactive user accepted an order');
        check($order->fresh()->driver_assigned_uuid===null,'Inactive user left assignment');
        $cases['inactive_user']=['result'=>'PASS','status'=>$result['status']];
    } finally {
        DB::table('users')->where('uuid',$user->uuid)->update(['status'=>$priorStatus]);
    }
    file_put_contents($testRoot.'/constraints-results.json',json_encode($cases,JSON_PRETTY_PRINT));
    echo 'Constraints PASS: '.count($cases).' checks',PHP_EOL;
} finally {
    resetDrivers();
}
