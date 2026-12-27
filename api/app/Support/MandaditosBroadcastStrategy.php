<?php

namespace App\Support;

use App\Services\MandaditosLogistics;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\AdhocDispatch\BroadcastStrategy;

class MandaditosBroadcastStrategy extends BroadcastStrategy
{
    public function dispatch(Order $order): void
    {
        if ($order->type !== 'mandaditos') { parent::dispatch($order); return; }
        app(MandaditosLogistics::class)->atomic($order->company_uuid, fn () => parent::dispatch($order), $order->getConnectionName());
    }

    public function redispatch(Order $order, bool $testing = false): int
    {
        if ($order->type !== 'mandaditos') { return parent::redispatch($order, $testing); }
        return app(MandaditosLogistics::class)->atomic($order->company_uuid, fn () => parent::redispatch($order, $testing), $order->getConnectionName());
    }

    protected function ping(Order $order, Driver $driver): void
    {
        if ($order->type !== 'mandaditos') { parent::ping($order, $driver); return; }
        $snapshot = clone $order;
        app(MandaditosLogistics::class)->afterCommitOnce($order, 'ping:'.$order->uuid.':'.$driver->uuid, function () use ($snapshot, $driver) {
            if (app(MandaditosLogistics::class)->eligible($driver->fresh())) {
                parent::ping($snapshot, $driver);
            }
        });
    }
}
