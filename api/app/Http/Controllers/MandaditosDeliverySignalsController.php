<?php

namespace App\Http\Controllers;

use App\Services\MandaditosDeliverySignals;
use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class MandaditosDeliverySignalsController extends Controller
{
    #[SkipAuthorizationCheck]
    public function order(Request $request, string $id, MandaditosDeliverySignals $signals)
    {
        $driver = DriverToken::driver();
        $admin = !$driver ? User::withoutGlobalScopes()->whereKey(session('user'))
            ->where('company_uuid', session('company'))->whereNull('deleted_at')->first() : null;
        abort_unless($driver || $admin?->isAdmin(), 403);
        $order = Order::withoutGlobalScopes()->where('company_uuid', session('company'))->where('type', 'mandaditos')
            ->whereNull('deleted_at')->where(fn ($q) => $q->where('uuid', $id)->orWhere('public_id', $id))
            ->when($driver, fn ($q) => $q->where('driver_assigned_uuid', $driver->uuid))->firstOrFail();
        $data = $signals->read($order);
        if ($request->isMethod('POST')) {
            $input = $request->validate(['action' => ['required', Rule::in(['arrived', 'support', 'emergency', 'resolve_emergency'])]]);
            $data = $signals->change($order, $input['action']);
        }
        if ($admin && $data['active'] && $data['emergency_at']) {
            $location = $order->driverAssigned?->location;
            $data['emergency_location'] = $location ? ['latitude' => $location->getLat(), 'longitude' => $location->getLng()] : null;
        }
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function tracking(Request $request, string $id)
    {
        abort_unless($request->hasValidSignature(), 404);
        $order = Order::withoutGlobalScopes()->where('public_id', $id)->where('type', 'mandaditos')
            ->whereNull('deleted_at')->firstOrFail();
        abort_unless($order->started && $order->status === 'enroute', 410, 'El seguimiento de este pedido terminó.');
        $location = $order->driverAssigned?->location;
        return response()->view('mandaditos.tracking', [
            'folio' => $order->public_id,
            'latitude' => $location?->getLat(),
            'longitude' => $location?->getLng(),
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
