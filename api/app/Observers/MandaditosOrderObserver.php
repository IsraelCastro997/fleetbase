<?php

namespace App\Observers;

use App\Services\MandaditosLogistics;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Observers\OrderObserver;
use Fleetbase\FleetOps\Support\TrackingPublisher;
use Fleetbase\Support\SocketCluster\SocketClusterService;

class MandaditosOrderObserver extends OrderObserver
{
    public function saving(Order $order): void
    {
        app(MandaditosLogistics::class)->guard($order);
        parent::saving($order);
    }

    public function updated(Order $order)
    {
        if ($order->type !== 'mandaditos') {
            return parent::updated($order);
        }
        if ($order->wasChanged('status') && $order->status === 'completed') {
            app(\App\Services\MandaditosFinance::class)->completed($order);
        }
        // Keep notifications after commit and exclude generic Fleet-Ops repricing.
        $snapshot = clone $order;
        $previous = $order->getOriginal('driver_assigned_uuid');
        $assignmentChanged = $order->wasChanged('driver_assigned_uuid');
        $statusChanged = $order->wasChanged('status');
        $order->getConnection()->afterCommit(function () use ($snapshot, $previous, $assignmentChanged, $statusChanged) {
            $this->invalidateCache($snapshot);
            if ($assignmentChanged) {
                if ($previous) {
                    $snapshot->notifyDriverUnassigned($previous);
                }
                if (!$snapshot->silentDriverAssignment) {
                    $snapshot->notifyDriverAssigned();
                }
            }
            app(TrackingPublisher::class)->orderChanged($snapshot);
            if ($statusChanged && TrackingPublisher::enabled()) {
                // Console's order detail listens for this event on the order's authorized channel.
                app(SocketClusterService::class)->send('order.'.$snapshot->public_id, [
                    'event' => 'order.updated',
                    'data' => ['id' => $snapshot->public_id, 'status' => $snapshot->status],
                ]);
            }
        });
    }
}
