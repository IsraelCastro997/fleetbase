<?php

$ctx = require __DIR__ . '/bootstrap-test.php';
$job = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$events = [];
$operationBegan = false;
Illuminate\Support\Facades\Event::listen('eloquent.saving: ' . Fleetbase\FleetOps\Models\Order::class, function ($order) use ($job, &$operationBegan) {
    if ($order->public_id === $job['order']) { $operationBegan = true; }
});
Illuminate\Support\Facades\Event::listen('Fleetbase\\FleetOps\\Events\\*', function ($eventName, $payload) use (&$events, &$operationBegan) {
    $events[] = ['event' => $eventName, 'during_attempt' => $operationBegan, 'transaction' => Illuminate\Support\Facades\DB::connection()->transactionLevel()];
});
Illuminate\Support\Facades\Event::listen('Fleetbase\\Events\\*', function ($eventName, $payload) use (&$events, &$operationBegan) {
    $events[] = ['event' => $eventName, 'during_attempt' => $operationBegan, 'transaction' => Illuminate\Support\Facades\DB::connection()->transactionLevel()];
});
$actor = \Fleetbase\Models\User::withoutGlobalScopes()->whereKey($job['user'])->firstOrFail();
session(['user' => $actor->uuid, 'company' => $actor->company_uuid]);
$request = Illuminate\Http\Request::create($job['path'], $job['method'], $job['body']);
$request->headers->set('Accept', 'application/json');
$request->headers->set('Authorization', 'Bearer ' . $job['token']);
$app->instance('request', $request);
$request->setLaravelSession(session()->driver());
if (!empty($job['fail'])) {
    Illuminate\Support\Facades\Event::listen('eloquent.saved: ' . Fleetbase\FleetOps\Models\Order::class, function ($order) use ($job) {
        if ($order->public_id === $job['order'] && $order->started) {
            throw new Illuminate\Http\Exceptions\HttpResponseException(response()->json(['error'=>'F011_INJECTED_FAILURE'],503));
        }
    });
}
$socket = stream_socket_client($job['barrier'], $errno, $error, 15);
if (!$socket) {
    throw new RuntimeException($error);
}
fwrite($socket, "READY\n");
stream_set_timeout($socket, 30);
if (trim(fgets($socket)) !== 'GO') {
    throw new RuntimeException('Barrier did not release.');
}
fclose($socket);
$approval = null;
if (isset($job['approval_exclude'])) {
    $approval = \Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes()->where('company_uuid', $company)->whereKey($job['approval_exclude']);
    $originalApproval = $approval->value('mandaditos_approved_at');
    $approval->update(['mandaditos_approved_at' => null]);
}
try {
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $status = $response->getStatusCode();
    $body = $response->getContent();
} catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
    $status = $e->getResponse()->getStatusCode();
    $body = $e->getResponse()->getContent();
} catch (Throwable $e) {
    $status = $e->getMessage() === 'F011_INJECTED_FAILURE' ? 503 : 500;
    $body = get_class($e) . ': ' . $e->getMessage();
} finally {
    $approval?->update(['mandaditos_approved_at' => $originalApproval ?? null]);
}
echo json_encode(['status' => $status, 'body' => $body, 'events' => $events], JSON_THROW_ON_ERROR), PHP_EOL;
