<?php

namespace App\Observers;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Observers\ManifestOrderObserver;

class MandaditosManifestOrderObserver extends ManifestOrderObserver
{
    public function created(Order $order): void
    {
        $this->afterCommit($order, fn ($snapshot) => parent::created($snapshot));
    }

    public function updated(Order $order): void
    {
        $this->afterCommit($order, fn ($snapshot) => parent::updated($snapshot));
    }

    public function deleted(Order $order): void
    {
        $this->afterCommit($order, fn ($snapshot) => parent::deleted($snapshot));
    }

    public function restored(Order $order): void
    {
        $this->afterCommit($order, fn ($snapshot) => parent::restored($snapshot));
    }

    private function afterCommit(Order $order, callable $callback): void
    {
        $snapshot = clone $order;
        if ($order->type === 'mandaditos') {
            $order->getConnection()->afterCommit(fn () => $callback($snapshot));
        } else {
            $callback($order);
        }
    }
}
