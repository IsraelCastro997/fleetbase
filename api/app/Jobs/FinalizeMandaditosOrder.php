<?php

namespace App\Jobs;

use App\Services\MandaditosLogistics;
use Fleetbase\FleetOps\Models\Order;

/** Handler registered through Laravel Bus; the original jobs stay intact. */
class FinalizeMandaditosOrder
{
    public function handle($job): void
    {
        $order = Order::withoutGlobalScopes()->whereKey($job->orderUuid)->first();
        if (!$order || $order->type !== 'mandaditos') {
            $job->handle();
            return;
        }
        app(MandaditosLogistics::class)->atomic($order->company_uuid, function () use ($order, $job) {
            $order->refresh();
            if (data_get($order->meta, 'mandaditos_finalized')) { return; }
            $meta = (array) $order->meta;
            $meta['mandaditos_finalized'] = true;
            $order->meta = $meta;
            $order->save();
            if ($order->dispatched && $order->driver_assigned_uuid) { $order->notifyDriverAssigned(); }
            event(new \Fleetbase\FleetOps\Events\OrderReady($order));
        }, $order->getConnectionName());
    }
}
