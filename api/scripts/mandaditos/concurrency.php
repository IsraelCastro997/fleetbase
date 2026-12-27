<?php

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderOffer;
use Fleetbase\FleetOps\Support\OrderOffers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

extract(require __DIR__ . '/bootstrap-test.php');
// Laravel's console handler can render an uncaught assertion without a
// failing process exit code. These scripts are test runners, not Artisan.
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, get_class($failure) . ': ' . $failure->getMessage() . PHP_EOL);
    exit(1);
});
$iterations = (int) ($argv[1] ?? 20);
if ($iterations < 1 || $iterations > 100) { throw new RuntimeException('Use 1..100 iterations'); }
$template = Order::withoutGlobalScopes()->where('company_uuid', $company)->where('type', 'mandaditos')->whereNotNull('payload_uuid')->firstOrFail();
$admin = Fleetbase\Models\User::withoutGlobalScopes()->where('company_uuid', $company)->where('email', 'operador@mandaditos.test')->firstOrFail();
$report = ['database' => 'mandaditos_f011_test', 'mysql_port' => 33307, 'php' => PHP_VERSION,
    'date' => date(DATE_ATOM), 'iterations' => $iterations, 'cases' => []];

function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
function resetDrivers(): void {
    global $company, $drivers;
    Order::withoutGlobalScopes()->where('company_uuid', $company)->where('type', 'mandaditos')->update(['status' => 'completed']);
    Driver::withoutGlobalScopes()->whereIn('uuid', $drivers->pluck('uuid'))->update([
        'current_job_uuid'=>null, 'online'=>1, 'status'=>'available', 'mandaditos_approved_at' => now(),
    ]);
}
function fixture(): Order {
    global $template, $company, $drivers;
    $row = $template->getAttributes();
    unset($row['id'], $row['mandaditos_active_driver']);
    $row['uuid'] = (string) Str::uuid();
    $row['public_id'] = 'order_' . strtolower(Str::random(12));
    $row['internal_id'] = 'F011' . strtoupper(Str::random(10));
    $row['status'] = 'dispatched'; $row['started'] = 0; $row['started_at'] = null;
    $row['deleted_at'] = null; $row['scheduled_at'] = null;
    $row['transaction_uuid'] = null; $row['purchase_rate_uuid'] = null;
    $row['dispatched'] = 1; $row['dispatched_at'] = date('Y-m-d H:i:s');
    if (array_key_exists('mandaditos_rate_ready', $row)) {
        // This harness starts with pre-F03 orders already dispatched.
        $row['mandaditos_rate_ready'] = true;
        $row['mandaditos_rate_pending'] = false;
    }
    $row['driver_assigned_uuid'] = null; $row['driver_assigned_at'] = null;
    $row['notes'] = 'F011 concurrency fixture';
    $row['created_at'] = $row['updated_at'] = date('Y-m-d H:i:s');
    $tracking = DB::table('tracking_numbers')->where('uuid', $template->tracking_number_uuid)->first();
    if ($tracking) {
        $tracking = (array) $tracking;
        unset($tracking['id']);
        $tracking['uuid'] = (string) Str::uuid();
        $tracking['public_id'] = 'tracking_' . strtolower(Str::random(12));
        $tracking['tracking_number'] = 'F011' . strtoupper(Str::random(12));
        $tracking['owner_uuid'] = $row['uuid'];
        DB::table('tracking_numbers')->insert($tracking);
        $row['tracking_number_uuid'] = $tracking['uuid'];
    }
    DB::table('orders')->insert($row);
    $order = Order::withoutGlobalScopes()->whereKey($row['uuid'])->firstOrFail();
    foreach ($drivers as $driver) { OrderOffers::record($order, $driver); }
    return $order;
}
function job(Order $order, Driver $driver, bool $admin = false): array {
    static $tokens = [];
    $userUuid = $admin ? $GLOBALS['admin']->uuid : $driver->user_uuid;
    $tokens[$userUuid] ??= Fleetbase\Models\User::withoutGlobalScopes()->whereKey($userUuid)->firstOrFail()->createToken('F011-race')->plainTextToken;
    return ['path' => $admin ? '/int/v1/orders/bulk-assign-driver' : '/v1/orders/' . $order->public_id . '/start',
        'method' => $admin ? 'PATCH' : 'POST', 'admin' => $admin,
        'action' => $admin ? 'bulkAssignDriver' : 'startOrder', 'order' => $order->public_id,
        'user' => $userUuid, 'token' => $tokens[$userUuid],
        'body' => $admin ? ['ids'=>[$order->uuid], 'driver'=>$driver->uuid] : ['assign'=>$driver->public_id]];
}
function race(array $jobs): array {
    global $testRoot;
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    check((bool)$server, 'Barrier server failed');
    $address = 'tcp://' . stream_socket_get_name($server, false);
    $processes = []; $clients = [];
    foreach ($jobs as $i => $job) {
        $job['barrier'] = $address;
        $file = $testRoot . '/job-' . $i . '.json';
        file_put_contents($file, json_encode($job));
        $process = proc_open([PHP_BINARY, __DIR__ . '/race-worker.php', $file],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__, 2), null, ['bypass_shell'=>true]);
        fclose($pipes[0]);
        $processes[] = [$process, $pipes];
    }
    foreach ($jobs as $_) {
        $client = stream_socket_accept($server, 30);
        check((bool)$client, 'Worker did not reach barrier');
        stream_set_timeout($client, 30);
        check(trim(fgets($client)) === 'READY', 'Worker not ready');
        $clients[] = $client;
    }
    foreach ($clients as $client) { fwrite($client, "GO\n"); fclose($client); }
    fclose($server);
    $results = [];
    foreach ($processes as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $exit = proc_close($process);
        $lines = explode("\n", trim($out));
        $result = json_decode(end($lines), true);
        check($exit === 0 && is_array($result) && isset($result['status']), 'Worker failure: ' . $out . $error);
        $results[] = $result;
    }
    return $results;
}
function snapshot(array $orders, array $results): array {
    global $domain, $company, $drivers;
    $persisted = Order::withoutGlobalScopes()->whereIn('uuid', array_map(fn ($o) => $o->uuid, $orders))->get();
    $active = $domain->active(Order::withoutGlobalScopes()->where('company_uuid', $company)->where('type', 'mandaditos')->whereNotNull('driver_assigned_uuid'))->get();
    foreach ($active->groupBy('driver_assigned_uuid') as $group) { check($group->count() === 1, 'Two active jobs for one driver'); }
    foreach ($drivers as $driver) {
        $current = $driver->fresh()->current_job_uuid;
        $expected = $active->firstWhere('driver_assigned_uuid', $driver->uuid)?->uuid;
        check($current === $expected, 'current_job_uuid inconsistent');
    }
    foreach ($results as $result) {
        check($result['status'] !== 500, 'Unexpected 500: ' . $result['body']);
        foreach ($result['events'] as $event) { check($event['transaction'] === 0, 'Domain event emitted before commit: ' . $event['event']); }
    }
    return ['responses'=>$results, 'orders'=>$persisted->map(fn ($o)=>['uuid'=>$o->uuid,'status'=>$o->status,'driver'=>$o->driver_assigned_uuid,'started'=>$o->started])->all(),
        'offers'=>OrderOffer::whereIn('order_uuid', $persisted->pluck('uuid'))->get(['order_uuid','driver_uuid','status'])->toArray(),
        'drivers'=>Driver::withoutGlobalScopes()->whereIn('uuid', $drivers->pluck('uuid'))->get(['uuid','online','status','current_job_uuid'])->toArray()];
}

try {
    foreach (($skipRaces ?? false) ? [] : ['C01','C02','C03','C04','C06','C07'] as $case) {
        for ($i=0; $i<$iterations; $i++) {
            resetDrivers();
            $orders = [fixture()];
            if (in_array($case, ['C02','C04','C06'], true)) { $orders[] = fixture(); }
            if ($case === 'C04') { $orders[] = fixture(); }
            if ($case === 'C07') { $domain->assign($orders[0], $drivers[0]); }
            $jobs = match ($case) {
                'C01' => [job($orders[0], $drivers[0]), job($orders[0], $drivers[1])],
                'C02' => [job($orders[0], $drivers[0]), job($orders[1], $drivers[0])],
                'C03' => array_map(fn ($d)=>job($orders[0],$d), $drivers->all()),
                'C04' => array_map(fn ($o)=>job($o,$drivers[0]), $orders),
                'C06' => [job($orders[0], $drivers[0], true),job($orders[1], $drivers[0])],
                'C07' => [job($orders[0], $drivers[1], true),job($orders[0], $drivers[2], true)],
            };
            $results = race($jobs);
            $snapshot = snapshot($orders,$results);
            $successes = count(array_filter($results,fn ($r)=>$r['status']>=200 && $r['status']<300));
            check($successes === ($case === 'C07' ? 2 : 1), $case . ' incorrect winners: ' . json_encode($results));
            $report['cases'][$case][] = $snapshot;
            file_put_contents($testRoot . '/concurrency-results.json', json_encode($report,JSON_PRETTY_PRINT));
        }
        echo $case . ' PASS x' . $iterations, PHP_EOL;
    }
} catch (Throwable $e) {
    $report['failure'] = $e->getMessage();
    file_put_contents($testRoot . '/concurrency-results.json', json_encode($report,JSON_PRETTY_PRINT));
    fwrite(STDERR, $e->getMessage() . PHP_EOL); exit(1);
}
