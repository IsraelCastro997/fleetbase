<?php

use App\Services\MandaditosEvidence;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

$skipRaces = true;
require __DIR__.'/concurrency.php';
$originalCompany = $company;
$organization = Company::firstOrCreate(['slug'=>'mandaditos-f011-security'], ['name'=>'Mandaditos F011 Security']);
$company = $organization->uuid;
$originalDrivers = $drivers;
$newDrivers = collect();
foreach ($originalDrivers as $index=>$prototype) {
    $email = 'f011-security-'.$index.'@mandaditos.test';
    $user = User::withoutGlobalScopes()->where('email',$email)->first();
    if (!$user) {
        $user = $prototype->user->replicate(['id','uuid','public_id','phone']);
        $user->email = $email; $user->company_uuid = $company; $user->save();
    }
    $driver = Driver::withoutGlobalScopes()->where('user_uuid',$user->uuid)->first();
    if (!$driver) {
        $driver = $prototype->replicate(['id','uuid','public_id','internal_id','current_job_uuid']);
        $driver->company_uuid = $company; $driver->user_uuid = $user->uuid; $driver->save();
    }
    $newDrivers->push($driver);
}
$drivers = $newDrivers;
session(['company'=>$company]);
Driver::withoutGlobalScopes()->whereIn('uuid', $drivers->pluck('uuid'))->update(['mandaditos_approved_at' => now()]);
$configurationData = json_decode(file_get_contents(dirname(__DIR__,4).'/mandaditos-docs/requirements/mandaditos-order-config.json'),true)['orderConfig'];
$configurationData['namespace'] = 'mandaditos-f011-security:order-config:mandaditos';
$configuration = OrderConfig::withoutGlobalScopes()->updateOrCreate(['company_uuid'=>$company,'key'=>'mandaditos'], $configurationData);
$template = clone $template; $template->company_uuid = $company; $template->order_config_uuid = $configuration->uuid;
resetDrivers(); $order = fixture();
$domain->assign($order,$drivers[0]);
$domain->atomic($company,fn ()=>$order->fresh()->forceFill(['status'=>'started','started'=>true])->save());
$domain->atomic($company,fn ()=>$order->fresh()->forceFill(['status'=>'at_store'])->save());
$domain->atomic($company,fn ()=>$order->fresh()->forceFill(['status'=>'shopping'])->save());
$image = imagecreatetruecolor(8,8); ob_start(); imagepng($image); $valid = base64_encode(ob_get_clean()); imagedestroy($image);
$actor = $drivers[0]->user;
$token = $actor->createToken('F011-security')->plainTextToken;
$tests = [];
function evidenceRequest(?User $user, ?string $token, string $company, array $body): Request {
    global $app;
    session()->flush(); session(['company'=>$company,'user'=>$user?->uuid]);
    $request = Request::create('/v1/orders/fixture/capture-photo','POST',$body);
    $request->headers->set('Accept','application/json');
    if ($token) {
        $request->headers->set('Authorization','Bearer '.$token);
        Auth::markPersonalAccessToken($request,PersonalAccessToken::findToken($token));
    }
    $app->instance('request',$request);
    return $request;
}
function expectRejection(string $label, callable $operation, array $statuses): void {
    global $tests;
    try { $operation(); throw new RuntimeException($label.' was accepted'); }
    catch (Illuminate\Validation\ValidationException $e) { $status=422; }
    catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { $status=$e->getStatusCode(); }
    catch (Illuminate\Database\Eloquent\ModelNotFoundException $e) { $status=404; }
    check(in_array($status,$statuses,true),$label.' unexpected status '.$status);
    $tests[$label] = ['status'=>$status,'result'=>'PASS'];
}
$service = app(MandaditosEvidence::class);
$body = ['photos'=>[$valid],'data'=>['activity_code'=>'purchased']];
$request = evidenceRequest(null,null,$company,$body);
expectRejection('anonymous',fn ()=>$service->capture($order->fresh(),$request,null),[404]);
$foreign = $drivers[1]->user; $foreignToken = $foreign->createToken('F011-other-driver')->plainTextToken;
$request = evidenceRequest($foreign,$foreignToken,$company,$body);
expectRejection('other_driver',fn ()=>$service->capture($order->fresh(),$request,null),[403]);
$outside = $originalDrivers[0]->user; $outsideToken=$outside->createToken('F011-other-company')->plainTextToken;
$request = evidenceRequest($outside,$outsideToken,$originalCompany,$body);
expectRejection('other_organization_driver',fn ()=>$service->capture($order->fresh(),$request,null),[404]);
$request = evidenceRequest($GLOBALS['admin'],null,$originalCompany,$body);
expectRejection('other_organization_admin',fn ()=>$service->capture($order->fresh(),$request,null),[404]);
foreach (['wrong_activity'=>['data'=>['activity_code'=>'completed']], 'not_image'=>['photos'=>[base64_encode('not an image')]],
    'invalid_base64'=>['photos'=>['%%%%']], 'too_large'=>['photos'=>[str_repeat('A',14*1024*1024+1)]]] as $label=>$change) {
    $request = evidenceRequest($actor,$token,$company,array_replace($body,$change));
    expectRejection($label,fn ()=>$service->capture($order->fresh(),$request,null),[422]);
}
$request=evidenceRequest($actor,$token,$company,$body);
expectRejection('manipulated_subject',fn ()=>$service->capture($order->fresh(),$request,'order_unrelated'),[404]);
$proof = $domain->atomic($company,fn ()=>$service->capture($order->fresh(),$request,null));
check($proof->raw_data === null && $proof->file->disk === 'mandaditos_evidence','Photo not private');
check($proof->data['actor_uuid'] === $actor->uuid && $proof->data['driver_uuid'] === $drivers[0]->uuid,'Actor missing');
check(!file_exists(public_path('storage/'.$proof->file->path)),'Private photo exposed in public storage');
$tests['valid_capture']=['result'=>'PASS','proof'=>$proof->public_id,'url'=>$proof->file_url];
$id=$proof->public_id.'.png';
evidenceRequest(null,null,$company,[]);
expectRejection('direct_unauthorized_read',fn ()=>$service->show($id),[404]);
evidenceRequest($foreign,$foreignToken,$company,[]);
expectRejection('other_driver_read',fn ()=>$service->show($id),[403]);
evidenceRequest($actor,$token,$company,[]);
check($service->show($id)->getStatusCode() === 200,'Authorized read failed');
$tests['authorized_read']=['result'=>'PASS','status'=>200];
expectRejection('missing_proof',fn ()=>$service->show('proof_missing.png'),[404]);
expectRejection('path_traversal',fn ()=>$service->show('../branding.png'),[404]);
$domain->atomic($company,fn ()=>$order->fresh()->forceFill(['status'=>'purchased'])->save());
$domain->atomic($company,fn ()=>$order->fresh()->forceFill(['status'=>'enroute'])->save());
try {
    $domain->atomic($company,fn ()=>$order->fresh()->forceFill(['status'=>'completed'])->save());
    throw new RuntimeException('Ticket incorrectly allowed delivery completion');
} catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
    check($e->getResponse()->getStatusCode()===422,'Wrong transition response');
    $tests['ticket_cannot_complete_delivery']=['result'=>'PASS','status'=>422];
}
// Generic Core file endpoints must not bypass the evidence actor policy.
foreach ([\Fleetbase\Http\Controllers\Api\v1\FileController::class,
    \Fleetbase\Http\Controllers\Internal\v1\FileController::class] as $index=>$controller) {
    $proofFile = $order->proofs()->first()->file;
    evidenceRequest($foreign,$foreignToken,$company,[]);
    expectRejection('generic_file_other_driver_'.$index,
        fn () => app($controller)->callAction('download',['id'=>$proofFile->uuid]),[403]);
    evidenceRequest($actor,$token,$company,['disk'=>'mandaditos_evidence']);
    expectRejection('generic_upload_private_disk_'.$index,
        fn () => app($controller)->callAction('upload',[]),[403]);
}
file_put_contents($testRoot.'/evidence-results.json',json_encode($tests,JSON_PRETTY_PRINT));
echo 'Evidence security PASS: '.count($tests).' checks',PHP_EOL;
