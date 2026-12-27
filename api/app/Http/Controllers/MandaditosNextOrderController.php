<?php

namespace App\Http\Controllers;

use App\Services\MandaditosLogistics;
use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class MandaditosNextOrderController extends Controller
{
    #[SkipAuthorizationCheck]
    public function showOrChange(Request $request, string $id, MandaditosLogistics $logistics)
    {
        $admin = User::withoutGlobalScopes()->whereKey(session('user'))->where('company_uuid', session('company'))
            ->whereNull('deleted_at')->first();
        abort_unless(!DriverToken::driver() && $admin?->isAdmin(), 403);

        $order = Order::withoutGlobalScopes()->where('company_uuid', $admin->company_uuid)->where('type', 'mandaditos')
            ->whereNull('deleted_at')->where('public_id', $id)->firstOrFail();
        $drivers = Driver::withoutGlobalScopes()->where('company_uuid', $order->company_uuid)->whereNull('deleted_at');
        if ($request->isMethod('PUT')) {
            $data = $request->validate(['driver' => ['present', 'nullable', 'string', 'max:64']]);
            $driver = $data['driver'] === null ? null : (clone $drivers)->where('public_id', $data['driver'])->firstOrFail();
            $logistics->changeNextDriver($order, $driver);
            $order->refresh();
        }

        $queued = $logistics->nextDriver($order);
        $canReserve = $logistics->canReserveNext($order);
        $options = $canReserve ? (clone $drivers)->whereNotNull('mandaditos_approved_at')->where('mandaditos_finance_blocked', false)
            ->whereHas('user', fn ($users) => $users->where('status', 'active'))
            ->whereExists(fn ($active) => $active->selectRaw('1')->from('orders')
                ->where('company_uuid', $order->company_uuid)->whereColumn('mandaditos_active_driver', 'drivers.uuid'))
            ->whereNotExists(fn ($next) => $next->selectRaw('1')->from('mandaditos_next_orders')
                ->where('company_uuid', $order->company_uuid)->whereColumn('driver_uuid', 'drivers.uuid')->where('order_uuid', '!=', $order->uuid))
            ->with('user')->get()->map(fn ($driver) => $this->identity($driver))->sortBy('name')->values() : [];

        return response()->json(['queued' => $queued ? $this->identity($queued) : null, 'drivers' => $options,
            'can_reserve' => $canReserve, 'assigned' => (bool) $order->driver_assigned_uuid]);
    }

    private function identity(Driver $driver): array
    {
        return ['id' => $driver->public_id, 'name' => $driver->name ?: $driver->public_id];
    }
}
