<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Fleetbase\FleetOps\Models\Driver;
use Illuminate\Support\Facades\DB;

class MandaditosReports
{
    public function overview(string $company, string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from, MandaditosFinance::ZONE)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, MandaditosFinance::ZONE)->addDay()->startOfDay()->utc();
        $movements = DB::table('mandaditos_finance_movements')->where('company_uuid', $company);
        $period = (clone $movements)->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $deliveries = (clone $period)->where('kind', 'delivery');
        $drivers = Driver::withoutGlobalScopes()->where('company_uuid', $company)->whereNull('deleted_at')->with('user')->get();
        $names = $drivers->mapWithKeys(fn ($driver) => [$driver->uuid => $driver->name]);
        $earnings = (clone $deliveries)->selectRaw('driver_uuid, COUNT(*) AS orders, SUM(earnings_cents) AS earnings_cents, SUM(earnings_cents IS NULL) AS pending')->groupBy('driver_uuid')->get()->keyBy('driver_uuid');
        $balances = (clone $movements)->selectRaw('driver_uuid, SUM(debt_cents) AS balance_cents')->groupBy('driver_uuid')->get()->keyBy('driver_uuid');
        $series = (clone $deliveries)->get(['created_at', 'earnings_cents'])->groupBy(
            fn ($row) => CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone(MandaditosFinance::ZONE)->toDateString()
        )->map(fn ($rows, $date) => ['date' => $date, 'orders' => $rows->count(), 'earnings_cents' => (int) $rows->sum('earnings_cents'),
            'pending' => $rows->whereNull('earnings_cents')->count()])->values();
        return [
            'from' => $from, 'to' => $to, 'currency' => 'MXN',
            'orders' => $deliveries->count(), 'earnings_cents' => (int) (clone $deliveries)->sum('earnings_cents'),
            'earnings_pending' => (clone $deliveries)->whereNull('earnings_cents')->count(),
            'receivable_cents' => (int) $balances->sum(fn ($row) => max(0, (int) $row->balance_cents)),
            'drivers' => $drivers->map(fn ($driver) => ['id' => $driver->public_id, 'name' => $driver->name,
                'orders' => (int) ($earnings[$driver->uuid]->orders ?? 0), 'earnings_cents' => (int) ($earnings[$driver->uuid]->earnings_cents ?? 0),
                'pending' => (int) ($earnings[$driver->uuid]->pending ?? 0), 'balance_cents' => (int) ($balances[$driver->uuid]->balance_cents ?? 0)]),
            'series' => $series,
            'ratings' => DB::table('mandaditos_order_ratings')->where('company_uuid', $company)->where('rated_at', '>=', $start)->where('rated_at', '<', $end)
                ->get(['folio', 'rating', 'rated_at as updated_at']),
            'payments' => DB::table('mandaditos_payment_receipts')->where('company_uuid', $company)->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->orderByDesc('created_at')->get(['uuid', 'driver_uuid', 'status', 'claimed_cents', 'verified_cents', 'confirmed_at', 'created_at'])
                ->map(function ($payment) use ($names) { $payment->driver_name = $names[$payment->driver_uuid] ?? $payment->driver_uuid; return $payment; }),
            'closures' => DB::table('mandaditos_finance_closures')->where('company_uuid', $company)->whereBetween('business_date', [$from, $to])->orderByDesc('business_date')->get()
                ->map(function ($closure) use ($names) {
                    $snapshot = json_decode($closure->snapshot, true, flags: JSON_THROW_ON_ERROR);
                    $snapshot['drivers'] = array_map(fn ($row) => $row + ['name' => $names[$row['driver_uuid']] ?? $row['driver_uuid']], $snapshot['drivers']);
                    $closure->details = $snapshot;
                    return $closure;
                }),
            'alerts' => DB::table('orders')->where('company_uuid', $company)->where('type', 'mandaditos')->whereNull('deleted_at')
                ->where('dispatched', true)->where('started', false)
                ->whereNotIn('status', MandaditosLogistics::TERMINAL)->where('dispatched_at', '<=', now()->subMinutes(5))
                ->get(['public_id', 'internal_id', 'dispatched_at']),
        ];
    }
}
