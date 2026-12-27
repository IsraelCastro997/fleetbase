<?php

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderOffer;
use Illuminate\Support\Facades\DB;

$skipRaces = true;
require __DIR__ . '/concurrency.php';
$checks = [];
try {
    resetDrivers(); $order = fixture();
    $first = race([job($order,$drivers[0])]);
    $repeat = race([job($order,$drivers[0])]);
    check($first[0]['status'] === 200 && $repeat[0]['status'] === 200, 'C05 replay failed');
    check($repeat[0]['events'] === [], 'C05 repeated effects');
    $checks['C05'] = snapshot([$order],$repeat);

    resetDrivers(); $order = fixture();
    $domain->atomic($company, fn () => $order->forceFill(['status'=>'canceled'])->save());
    $results = race([job($order,$drivers[0])]);
    check(in_array($results[0]['status'],[403,409],true), 'C08 canceled order refusal failed: '.json_encode($results));
    $checks['C08'] = snapshot([$order],$results);

    resetDrivers(); $order = fixture(); $other = fixture();
    $first = race([job($order,$drivers[0])]);
    check($first[0]['status'] === 200, 'C09 setup failed');
    $results = race([job($other,$drivers[0]),job($other,$drivers[0],true)]);
    check(array_column($results,'status') === [409,409], 'C09 busy driver accepted/assigned');
    $checks['C09'] = snapshot([$order,$other],$results);

    foreach (['blocked','offline','unapproved'] as $state) {
        resetDrivers(); $order = fixture();
        if ($state === 'blocked') { Driver::withoutGlobalScopes()->whereKey($drivers[0]->uuid)->update(['status'=>'blocked']); }
        if ($state === 'offline') { Driver::withoutGlobalScopes()->whereKey($drivers[0]->uuid)->update(['online'=>0]); }
        $request = job($order,$drivers[0]);
        if ($state === 'unapproved') { $request['approval_exclude'] = $drivers[0]->uuid; }
        $results = race([$request]);
        check(in_array($results[0]['status'],[403,409],true), 'C10 ineligible driver accepted: ' . $state . json_encode($results));
        $checks['C10'][$state] = snapshot([$order],$results);
    }

    resetDrivers(); $order = fixture();
    $request = job($order,$drivers[0]); $request['fail'] = true;
    $results = race([$request]);
    $attemptEvents = array_filter($results[0]['events'], fn ($event) => $event['during_attempt']);
    check($results[0]['status'] === 503 && $attemptEvents === [], 'C11 rollback response/events: '.json_encode($results));
    $persisted = $order->fresh();
    check(!$persisted->driver_assigned_uuid && !$persisted->started && $persisted->status === 'dispatched', 'C11 partial order survived');
    check(!OrderOffer::where('order_uuid',$order->uuid)->where('status','!=','pending')->exists(), 'C11 offer change survived');
    $checks['C11'] = snapshot([$order],$results);

    resetDrivers(); $order = fixture();
    $results = race([job($order,$drivers[0])]); check($results[0]['status'] === 200,'C12 setup failed');
    $user = Fleetbase\Models\User::withoutGlobalScopes()->whereKey($drivers[0]->user_uuid)->firstOrFail();
    $token = $user->createToken('F011-evidence')->plainTextToken;
    session(['company'=>$company, 'user'=>$user->uuid]);
    $image = imagecreatetruecolor(4,4); ob_start(); imagepng($image); $png = base64_encode(ob_get_clean()); imagedestroy($image);
    foreach (['at_store','shopping','purchased','enroute','completed'] as $code) {
        if (in_array($code,['purchased','completed'],true)) {
            $request = Illuminate\Http\Request::create('/v1/orders/'.$order->public_id.'/capture-photo','POST',
                ['photos'=>[$png], 'data'=>['activity_code'=>$code]]);
            $request->headers->set('Authorization','Bearer '.$token);
            Fleetbase\Support\Auth::markPersonalAccessToken($request, Laravel\Sanctum\PersonalAccessToken::findToken($token));
            $app->instance('request',$request);
            $domain->atomic($company, fn () => app(App\Services\MandaditosEvidence::class)->capture($order->fresh(),$request,null));
        }
        $domain->atomic($company, function () use ($order,$code) {
            $current = $order->fresh();
            $activity = $current->config()->activities()->firstWhere('code',$code);
            check((bool)$current->updateActivity($activity),'C12 activity failed: '.$code);
        });
    }
    $next = fixture(); $results = race([job($next,$drivers[0])]);
    check($order->fresh()->status === 'completed' && $results[0]['status'] === 200, 'C12 driver not freed');
    $checks['C12'] = snapshot([$order,$next],$results);
    file_put_contents($testRoot.'/checks-results.json',json_encode($checks,JSON_PRETTY_PRINT));
    foreach (array_keys($checks) as $case) { echo $case.' PASS',PHP_EOL; }
} catch (Throwable $e) {
    $checks['failure'] = get_class($e).': '.$e->getMessage();
    file_put_contents($testRoot.'/checks-results.json',json_encode($checks,JSON_PRETTY_PRINT));
    fwrite(STDERR,$checks['failure'].PHP_EOL); exit(1);
}
