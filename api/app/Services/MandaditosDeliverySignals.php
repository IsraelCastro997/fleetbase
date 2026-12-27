<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Proof;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class MandaditosDeliverySignals
{
    private function dwellSeconds(string $company): ?int
    {
        $policy = app(MandaditosFinance::class)->policy($company);
        $raw = $policy['arrival_dwell_seconds'] ?? config('mandaditos.arrival_dwell_seconds');
        $dwell = filter_var($raw, FILTER_VALIDATE_INT);
        return ($dwell && $dwell >= 1) ? (int) $dwell : null;
    }

    private function prepare(Order $order): void
    {
        $table = $order->getConnection()->table('mandaditos_delivery_signals');
        $table->insertOrIgnore(['order_uuid' => $order->uuid, 'company_uuid' => $order->company_uuid, 'driver_uuid' => $order->driver_assigned_uuid]);
        $table->where('order_uuid', $order->uuid)
            ->where(fn ($q) => $q->whereNull('driver_uuid')->orWhere('driver_uuid', '!=', $order->driver_assigned_uuid))
            ->update(['driver_uuid' => $order->driver_assigned_uuid, 'near_since' => null, 'position_at' => null,
                'arrived_at' => null, 'arrival_source' => null, 'emergency_at' => null, 'support_at' => null]);
    }

    public function position(\Fleetbase\FleetOps\Models\Driver $driver, ?float $accuracy): void
    {
        app(MandaditosLogistics::class)->atomic($driver->company_uuid, function () use ($driver, $accuracy) {
            $order = Order::withoutGlobalScopes()->where('company_uuid', $driver->company_uuid)
                ->where('type', 'mandaditos')->where('driver_assigned_uuid', $driver->uuid)
                ->whereNull('deleted_at')->where('started', true)->where('status', 'enroute')->first();
            if (!$order) return;
            $db = $order->getConnection();
            $this->prepare($order);
            $query = $db->table('mandaditos_delivery_signals')->where('order_uuid', $order->uuid);
            $state = (clone $query)->first();
            if ($state->arrived_at) return;
            $location = $driver->fresh()->location;
            $destination = $order->payload?->dropoff?->location;
            if (!$destination && $order->payload) {
                $destination = $order->payload->waypointMarkers()->whereNull('deleted_at')->orderByDesc('order')->first()?->place?->location;
            }
            $dwell = $this->dwellSeconds($driver->company_uuid);
            if (!$location || !$destination || $accuracy === null || $accuracy < 0 || $accuracy > 50 || !$dwell) {
                $query->update(['near_since' => null]);
                return;
            }
            $lat1 = deg2rad($location->getLat());
            $lat2 = deg2rad($destination->getLat());
            $a = sin(($lat2 - $lat1) / 2) ** 2
                + cos($lat1) * cos($lat2) * sin(deg2rad($destination->getLng() - $location->getLng()) / 2) ** 2;
            $distance = 6371000 * 2 * asin(sqrt(min(1, max(0, $a))));
            $query->update(['position_at' => now()]);
            if ($distance > 100) {
                $query->update(['near_since' => null]);
            } elseif (!$state->near_since || !$state->position_at || \Illuminate\Support\Carbon::parse($state->position_at)->diffInSeconds(now(), false) > 30) {
                $query->update(['near_since' => now()]);
            } elseif (\Illuminate\Support\Carbon::parse($state->near_since)->diffInSeconds(now(), false) >= $dwell) {
                $query->whereNull('arrived_at')->update(['arrived_at' => now(), 'arrival_source' => 'geofence']);
            }
        }, $driver->getConnectionName());
    }

    public function read(Order $order): array
    {
        $active = $order->started && !in_array($order->status, MandaditosLogistics::TERMINAL, true);
        $signals = $order->getConnection()->table('mandaditos_delivery_signals')->where('order_uuid', $order->uuid)
            ->where('driver_uuid', $order->driver_assigned_uuid)->first();
        $proofs = Proof::withoutGlobalScopes()
            ->with('file')
            ->where('company_uuid', $order->company_uuid)
            ->where('order_uuid', $order->uuid)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->get()
            ->map(function (Proof $proof) {
                $file = $proof->file;
                $uri = null;
                if ($file && $file->disk === 'mandaditos_evidence' && $file->path && Storage::disk('mandaditos_evidence')->exists($file->path)) {
                    $uri = 'data:image/png;base64,' . base64_encode(Storage::disk('mandaditos_evidence')->get($file->path));
                }
                return [
                    'id' => $proof->public_id,
                    'label' => $proof->remarks ?: 'Evidencia',
                    'activity_code' => $proof->data['activity_code'] ?? null,
                    'captured_at' => $proof->data['captured_at'] ?? optional($proof->created_at)->toIso8601String(),
                    'data_uri' => $uri,
                ];
            })
            ->values()
            ->all();

        return [
            'active' => $active,
            'arrived_at' => $signals?->arrived_at,
            'emergency_at' => $active ? $signals?->emergency_at : null,
            'support_at' => $signals?->support_at,
            'tracking_url' => $active && $order->status === 'enroute'
                ? URL::temporarySignedRoute('mandaditos.tracking', now()->addHours(2), ['id' => $order->public_id])
                : null,
            'dwell_seconds' => $this->dwellSeconds($order->company_uuid),
            'proofs' => $proofs,
        ];
    }

    public function change(Order $order, string $action): array
    {
        return app(MandaditosLogistics::class)->atomic($order->company_uuid, function () use ($order, $action) {
            $order->refresh();
            abort_unless($this->read($order)['active'], 409, 'El pedido debe estar activo.');
            $db = $order->getConnection();
            $this->prepare($order);
            $row = $db->table('mandaditos_delivery_signals')->where('order_uuid', $order->uuid);
            if ($action === 'arrived') {
                abort_unless($order->status === 'enroute', 409, 'Marca En camino antes de avisar tu llegada.');
                $row->whereNull('arrived_at')->update(['arrived_at' => now(), 'arrival_source' => 'manual']);
            } elseif ($action === 'emergency') {
                $row->whereNull('emergency_at')->update(['emergency_at' => now()]);
            } elseif ($action === 'resolve_emergency') {
                $row->update(['emergency_at' => null]);
            } elseif ($action === 'support') {
                $row->update(['support_at' => now()]);
            }
            return $this->read($order);
        }, $order->getConnectionName());
    }
}
