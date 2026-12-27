<?php

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\TrackingPublisher;
use Fleetbase\Support\SocketCluster\SocketClusterService;

$skipRaces = true;
require __DIR__.'/concurrency.php';

resetDrivers();
$source = fixture();
$places = Place::withoutGlobalScopes()->where('company_uuid', $company)
    ->whereNull('deleted_at')->orderBy('uuid')->limit(3)->pluck('uuid');
check($places->count() === 3, 'Three existing test locations are required.');

$marker = 'F01-MULTISTORE-'.bin2hex(random_bytes(4));
$create = array_replace(job($source, $drivers[0], true), [
    'path' => '/int/v1/orders', 'method' => 'POST',
    'body' => ['order' => [
        'type' => 'mandaditos', 'order_config_uuid' => $source->order_config_uuid,
        'internal_id' => $marker, 'adhoc' => true, 'dispatched' => false,
        'payload' => ['waypoints' => [
            ['place_uuid' => $places[0], 'type' => 'pickup'],
            ['place_uuid' => $places[1], 'type' => 'pickup'],
            ['place_uuid' => $places[2], 'type' => 'dropoff'],
        ]],
    ]],
]);
$result = race([$create])[0];
check(in_array($result['status'], [200, 201], true), 'Multi-store create returned '.$result['status']);
$order = Order::withoutGlobalScopes()->where('company_uuid', $company)->where('internal_id', $marker)->firstOrFail();
check($order->payload->waypointMarkers()->orderBy('order')->pluck('place_uuid')->all() === $places->all(),
    'The request did not persist the two stores and destination in order.');
check(!$order->dispatched, 'The fixture was already dispatched before the explicit action.');
echo 'MULTI-STORE CREATE PASS ', $order->public_id, ' HTTP ', $result['status'], PHP_EOL;

$dispatch = array_replace(job($order, $drivers[0], true), [
    'path' => '/int/v1/orders/dispatch', 'body' => ['order' => $order->uuid],
]);
$result = race([$dispatch])[0];
check($result['status'] === 200 && $order->fresh()->dispatched, 'Immediate dispatch returned '.$result['status']);
echo 'IMMEDIATE DISPATCH HTTP PASS', PHP_EOL;

foreach ([$drivers[0], $drivers[1]] as $driver) {
    $result = race([job($order, $driver, true)])[0];
    check($result['status'] === 200 && $order->fresh()->driver_assigned_uuid === $driver->uuid,
        'Administrative assignment did not persist: HTTP '.$result['status']);
    check($driver->fresh()->current_job_uuid === $order->uuid, 'The assigned driver was not reserved.');
}
check($drivers[0]->fresh()->current_job_uuid === null, 'Reassignment did not release the first driver.');
check($order->fresh()->payload->waypointMarkers()->orderBy('order')->pluck('place_uuid')->all() === $places->all(),
    'Assigning a driver changed the route.');
echo 'ASSIGN AND REASSIGN HTTP PASS; THREE STOPS PRESERVED', PHP_EOL;

check(TrackingPublisher::enabled(), 'SocketCluster authorization must be enabled for this test.');
$socket = new class extends SocketClusterService {
    public array $statusEvents = [];

    public function send($channel, array $data = []): bool
    {
        if (($data['event'] ?? null) === 'order.updated') {
            $this->statusEvents[] = [$channel, $data, \Illuminate\Support\Facades\DB::transactionLevel()];
        }

        return true;
    }
};
$app->instance(SocketClusterService::class, $socket);
$rollback = new RuntimeException('rollback fixture');
try {
    $domain->atomic($company, function () use ($order, $rollback) {
        $order->fresh()->forceFill(['status' => 'started'])->save();
        throw $rollback;
    });
} catch (RuntimeException $error) {
    if ($error !== $rollback) {
        throw $error;
    }
}
check($socket->statusEvents === [] && $order->fresh()->status === 'dispatched', 'Rollback emitted a status or retained it.');
$domain->atomic($company, function () use ($order, $socket) {
    $order->fresh()->forceFill(['status' => 'started'])->save();
    check($socket->statusEvents === [], 'The event was sent before the commit.');
});
check($socket->statusEvents === [[
    'order.'.$order->public_id,
    ['event' => 'order.updated', 'data' => ['id' => $order->public_id, 'status' => 'started']],
    0,
]], 'The status update was not published exactly once on the order channel after commit.');
echo 'ORDER STATUS EVENT PASS; ROLLBACK SILENT AND PUBLICATION AFTER COMMIT', PHP_EOL;
