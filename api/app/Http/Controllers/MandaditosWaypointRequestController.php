<?php

namespace App\Http\Controllers;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderWaypointRequestController;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Http\Request;

class MandaditosWaypointRequestController extends OrderWaypointRequestController
{
    public function create(string $id, Request $request)
    {
        $isMandaditos = Order::where('company_uuid', session('company'))
            ->where('type', 'mandaditos')
            ->where(fn ($order) => $order->where('uuid', $id)->orWhere('public_id', $id))
            ->exists();
        abort_if($isMandaditos, 403, 'Route changes from the driver are disabled for Mandaditos.');

        return parent::create($id, $request);
    }
}
