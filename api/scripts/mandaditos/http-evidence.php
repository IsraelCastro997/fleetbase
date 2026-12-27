<?php

use Fleetbase\FleetOps\Models\Proof;

$skipRaces = true;
require __DIR__.'/concurrency.php';
resetDrivers(); $order = fixture();
$domain->assign($order,$drivers[0]);
foreach (['started','at_store','shopping'] as $status) {
    $domain->atomic($company,fn ()=>$order->fresh()->forceFill(['status'=>$status,'started'=>true])->save());
}
$image=imagecreatetruecolor(8,8); ob_start(); imagepng($image); $valid=base64_encode(ob_get_clean()); imagedestroy($image);
$path='/v1/orders/'.$order->public_id.'/capture-photo';
$base=job($order,$drivers[0]); $base['path']=$path;
$base['body']=['photos'=>[$valid],'data'=>['activity_code'=>'purchased']];
$cases=[];
function requestCase(string $label,array $request,array $statuses): array {
    global $cases;
    $result=race([$request])[0];
    check(in_array($result['status'],$statuses,true),$label.': '.json_encode($result));
    $cases[$label]=['status'=>$result['status'],'result'=>'PASS'];
    return $result;
}
$adminSchedule = job($order, $drivers[0], true);
requestCase('administrative_schedule_blocked', array_replace($adminSchedule, [
    'path' => '/int/v1/orders/schedule',
    'body' => ['order' => $order->uuid, 'scheduled_at' => now()->addDay()->toIso8601String(),
        'driver_id' => $drivers[1]->uuid],
]), [409]);
requestCase('public_schedule_blocked', array_replace($adminSchedule, [
    'path' => '/v1/orders/'.$order->public_id.'/schedule',
    'body' => ['date' => now()->addDay()->toDateString(), 'timezone' => 'America/Mexico_City'],
]), [409]);
check($order->fresh()->scheduled_at === null &&
    $order->fresh()->driver_assigned_uuid === $drivers[0]->uuid, 'Rejected schedule changed the order');
requestCase('advanced_waypoint_blocked', array_replace($base, [
    'path' => '/v1/orders/'.$order->public_id.'/waypoint-requests',
    'body' => ['latitude' => 22.63, 'longitude' => -103.90],
]), [403]);
requestCase('anonymous',array_replace($base,['token'=>'invalid']),[401,403]);
$other=job($order,$drivers[1]);
requestCase('other_driver',array_replace($base,['user'=>$other['user'],'token'=>$other['token']]),[403,404]);
requestCase('missing_order',array_replace($base,['path'=>'/v1/orders/order_missing/capture-photo']),[404]);
requestCase('subject_tampering',array_replace($base,['path'=>$path.'/order_other']),[404]);
requestCase('wrong_activity',array_replace($base,['body'=>['photos'=>[$valid],'data'=>['activity_code'=>'completed']]]),[422]);
requestCase('not_image',array_replace($base,['body'=>['photos'=>[base64_encode('not an image')],'data'=>['activity_code'=>'purchased']]]),[422]);
requestCase('missing_photo',array_replace($base,['body'=>['data'=>['activity_code'=>'purchased']]]),[422]);
$wide=imagecreatetruecolor(4097,1); ob_start(); imagepng($wide); $widePng=base64_encode(ob_get_clean()); imagedestroy($wide);
requestCase('dimensions',array_replace($base,['body'=>['photos'=>[$widePng],'data'=>['activity_code'=>'purchased']]]),[422]);
requestCase('photo_count_limit', array_replace($base, ['body' => [
    'photos' => array_fill(0, 4, $valid), 'data' => ['activity_code' => 'purchased'],
]]), [422]);
$oversized = base64_encode(str_pad(base64_decode($valid, true), 10 * 1024 * 1024 + 1, "\0"));
requestCase('photo_byte_limit', array_replace($base, ['body' => [
    'photos' => [$oversized], 'data' => ['activity_code' => 'purchased'],
]]), [422]);
unset($oversized);
requestCase('valid_capture',$base,[200,201]);
$proof=Proof::withoutGlobalScopes()->where('order_uuid',$order->uuid)->with('file')->firstOrFail();
$read=array_replace($base,['method'=>'GET','path'=>'/v1/mandaditos/evidence/'.$proof->public_id.'.png?base64=true','body'=>[]]);
requestCase('authorized_read',$read,[200]);
$adminRead=job($order,$drivers[0],true);
requestCase('authorized_admin_read',array_replace($read,['user'=>$adminRead['user'],'token'=>$adminRead['token']]),[200]);
requestCase('anonymous_read',array_replace($read,['token'=>'invalid']),[401,403]);
requestCase('other_driver_read',array_replace($read,['user'=>$other['user'],'token'=>$other['token']]),[403,404]);
$foreignCompany = \Fleetbase\Models\Company::firstOrCreate(
    ['slug' => 'mandaditos-f011-security'], ['name' => 'Mandaditos F011 Security']
);
$foreign = \Fleetbase\Models\User::withoutGlobalScopes()->where('email', 'f013-foreign-admin@mandaditos.test')->first();
if (!$foreign) {
    $foreign = $admin->replicate(['id', 'uuid', 'public_id', 'phone', 'username', 'slug', 'remember_token']);
    $foreign->name = 'Administrador ficticio F013';
    $foreign->username = 'f013-foreign-admin';
    $foreign->slug = 'f013-foreign-admin';
    $foreign->email = 'f013-foreign-admin@mandaditos.test';
    $foreign->password = \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(40));
    $foreign->company_uuid = $foreignCompany->uuid;
    $foreign->save();
}
$foreignAuth = ['user' => $foreign->uuid, 'token' => $foreign->createToken('F013-evidence')->plainTextToken];
requestCase('foreign_organization_capture', array_replace($base, $foreignAuth), [404]);
requestCase('foreign_organization_read', array_replace($read, $foreignAuth), [404]);
requestCase('generic_download_blocked',array_replace($read,['path'=>'/v1/files/'.$proof->file->public_id.'/download']),[403]);
$advance=array_replace($base,['method'=>'PATCH','path'=>'/v1/orders/'.$order->public_id.'/update-activity',
    'body'=>['activity'=>['code'=>'purchased'],'proof'=>'proof_unrelated']]);
requestCase('activity_proof_tampering',$advance,[422]);
check($order->fresh()->status==='shopping','Rejected proof advanced the order');
unset($advance['body']['proof']);
requestCase('advance_with_server_proof',$advance,[200]);
check($order->fresh()->status==='purchased','Validated proof did not advance the order');
file_put_contents($testRoot.'/http-evidence-results.json',json_encode($cases,JSON_PRETTY_PRINT));
echo 'HTTP evidence PASS: '.count($cases).' checks',PHP_EOL;
