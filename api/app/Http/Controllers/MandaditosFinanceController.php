<?php

namespace App\Http\Controllers;

use App\Services\MandaditosFinance;
use App\Services\MandaditosFinanceCalendar;
use App\Services\MandaditosLogistics;
use App\Services\MandaditosPaymentReceipts;
use App\Services\MandaditosReceiptReader;
use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\OrderOffer;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MandaditosFinanceController extends Controller
{
    public function __construct(private MandaditosFinance $finance, private MandaditosPaymentReceipts $receipts) {}

    private function admin(): User
    {
        $user = User::withoutGlobalScopes()->whereKey(session('user'))->where('company_uuid', session('company'))->whereNull('deleted_at')->first();
        abort_unless(!DriverToken::driver() && $user?->isAdmin(), 403);
        abort_unless(OrderConfig::where('company_uuid', $user->company_uuid)->where('key', 'mandaditos')->exists(), 404);
        return $user;
    }

    private function driver(): Driver
    {
        $driver = DriverToken::driver();
        abort_unless($driver && $driver->company_uuid === session('company') && $driver->user_uuid === session('user'), 403);
        abort_unless(OrderConfig::where('company_uuid', $driver->company_uuid)->where('key', 'mandaditos')->exists(), 404);
        return $driver;
    }

    private function json(array $data)
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    #[SkipAuthorizationCheck]
    public function adminOverview(Request $request)
    {
        $admin = $this->admin();
        $company = $admin->company_uuid;
        $driver = $request->filled('driver_id') ? Driver::where('company_uuid', $company)
            ->where(fn ($q) => $q->whereKey($request->input('driver_id'))->orWhere('public_id', $request->input('driver_id')))->firstOrFail() : null;
        $settings = $this->finance->settings($company);
        return $this->json([
            'summary' => $driver ? $this->summary($driver) : null,
            'accounts' => DB::table('mandaditos_bank_accounts')->where('company_uuid', $company)->orderBy('created_at')->get()
                ->map(fn ($row) => $this->finance->account($company, $row->uuid, false)),
            'primary_account_uuid' => $settings?->primary_account_uuid,
            'policy' => $this->finance->policy($company),
            'receipts' => $this->receipts->query($company, $driver?->uuid)->orderByDesc('created_at')->limit(100)->get(),
            'closures' => $this->closures($company),
        ]);
    }

    private function closures(string $company): array
    {
        $rows = DB::table('mandaditos_finance_closures')->where('company_uuid', $company)
            ->orderByDesc('business_date')->limit(31)->get();
        $drivers = $rows->flatMap(fn ($row) => array_column(json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR)['drivers'], 'driver_uuid'))->unique();
        $names = Driver::where('company_uuid', $company)->whereIn('uuid', $drivers)->get()->mapWithKeys(fn ($driver) => [$driver->uuid => $driver->name]);
        $money = static fn (?int $cents): string => $cents === null ? 'pendiente' : '$'.intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT).' MXN';
        return $rows->map(function ($row) use ($names, $money) {
            $summary = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $lines = ['Pedidos entregados '.$summary['orders'], 'Total pendiente '.$money($summary['receivable_cents'])];
            foreach ($summary['drivers'] as $driver) {
                $lines[] = ($names[$driver['driver_uuid']] ?? $driver['driver_uuid']).' · '.$driver['orders'].' entregas · ganancia '.$money($driver['earnings_cents']).' · saldo '.$money($driver['balance_cents']);
            }
            return ['business_date' => $row->business_date, 'snapshot' => implode("\n", $lines), 'details' => $summary];
        })->all();
    }

    private function summary(Driver $driver): array
    {
        $company = $driver->company_uuid;
        $movements = $this->finance->movements($company, $driver->uuid);
        $local = CarbonImmutable::now(MandaditosFinance::ZONE);
        $periods = [];
        foreach (['today' => $local->startOfDay(), 'week' => $local->startOfWeek(), 'month' => $local->startOfMonth()] as $label => $start) {
            $query = (clone $movements)->where('kind', 'delivery')->where('created_at', '>=', $start->utc());
            $periods[$label] = ['known_cents' => (int) (clone $query)->sum('earnings_cents'), 'pending' => $query->whereNull('earnings_cents')->count()];
        }
        return [
            'currency' => 'MXN', 'balance_cents' => $this->finance->balance($company, $driver->uuid),
            'blocked' => (bool) $driver->mandaditos_finance_blocked, 'earnings' => $periods, 'account' => $this->finance->account($company),
            'movements' => (clone $movements)->where('kind', '!=', 'cash_report')->orderByDesc('id')->limit(100)->get(),
            'notices' => DB::table('mandaditos_finance_notices')->where('company_uuid', $company)->where('driver_uuid', $driver->uuid)
                ->orderByDesc('id')->limit(30)->get(),
        ];
    }

    #[SkipAuthorizationCheck]
    public function driverOverview()
    {
        $driver = $this->driver();
        return $this->json($this->summary($driver) + ['receipts' => $this->receipts->query($driver->company_uuid, $driver->uuid)
            ->orderByDesc('created_at')->limit(100)->get(['uuid', 'status', 'claimed_cents', 'verified_cents', 'note', 'created_at'])]);
    }

    #[SkipAuthorizationCheck]
    public function offer(string $id)
    {
        $driver = $this->driver();
        abort_unless(app(MandaditosLogistics::class)->eligible($driver), 404);
        $order = Order::where('public_id', $id)->where('company_uuid', $driver->company_uuid)
            ->where('type', 'mandaditos')->where('dispatched', true)->whereNull('driver_assigned_uuid')->firstOrFail();
        abort_unless(OrderOffer::where('company_uuid', $driver->company_uuid)->where('driver_uuid', $driver->uuid)
            ->where('order_uuid', $order->uuid)->where('status', OrderOffer::PENDING)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists(), 404);
        $rate = DB::table('mandaditos_rate_events')->where('company_uuid', $driver->company_uuid)->where('order_uuid', $order->uuid)
            ->orderByDesc('id')->first();
        return $this->json(['earnings_cents' => $this->finance->earnings($rate?->action === 'confirmed' ? (int) $rate->amount_cents : null,
            json_decode($rate?->snapshot ?? '{}', true, flags: JSON_THROW_ON_ERROR))]);
    }

    #[SkipAuthorizationCheck]
    public function bank(Request $request)
    {
        $admin = $this->admin();
        $input = $request->validate([
            'action' => 'required|in:create,activate,deactivate,primary',
            'account_uuid' => 'required_unless:action,create|uuid|prohibited_if:action,create',
            'bank' => 'required_if:action,create|string|max:120',
            'holder' => 'required_if:action,create|string|max:160',
            'destination' => ['required_if:action,create', 'string', 'regex:/^(?:[0-9]{16}|[0-9]{18})$/D'],
        ]);
        return $this->json(['uuid' => $this->finance->bankChange($admin->company_uuid, $admin->uuid, $input)]);
    }

    #[SkipAuthorizationCheck]
    public function policy(Request $request)
    {
        $admin = $this->admin();
        $data = $request->validate([
            'earnings_basis_points' => 'nullable|integer|min:0|max:10000',
            'day_one_at' => 'nullable|date_format:H:i',
            'day_two_at' => 'nullable|date_format:H:i|before:12:00',
            'block_at' => 'nullable|date_format:H:i',
            'arrival_dwell_seconds' => 'nullable|integer|min:1|max:600',
        ]);
        app(MandaditosLogistics::class)->atomic($admin->company_uuid, function () use ($admin, $data) {
            $previous = $this->finance->policy($admin->company_uuid);
            $policy = array_replace($previous, $data);
            if ($policy == $previous) return;
            $policy['version'] = ($previous['version'] ?? 0) + 1;
            DB::table('mandaditos_finance_policies')->insert([
                'company_uuid' => $admin->company_uuid, 'version' => $policy['version'], 'policy' => json_encode($policy, JSON_THROW_ON_ERROR),
                'actor_uuid' => $admin->uuid, 'created_at' => now(),
            ]);
            DB::table('mandaditos_finance_settings')->updateOrInsert(['company_uuid' => $admin->company_uuid], [
                'policy' => json_encode($policy, JSON_THROW_ON_ERROR), 'actor_uuid' => $admin->uuid, 'updated_at' => now(),
            ]);
            app(MandaditosFinanceCalendar::class)->tick($admin->company_uuid, CarbonImmutable::now());
        });
        return $this->json(['policy' => $this->finance->policy($admin->company_uuid)]);
    }

    #[SkipAuthorizationCheck]
    public function cash(Request $request, string $id)
    {
        $driver = $this->driver();
        $order = Order::where('company_uuid', $driver->company_uuid)->where('type', 'mandaditos')->where('driver_assigned_uuid', $driver->uuid)
            ->where(fn ($q) => $q->whereKey($id)->orWhere('public_id', $id))->firstOrFail();
        $input = $request->validate(['products_cents' => 'required|integer|min:0|max:100000000', 'cash_cents' => 'required|integer|min:0|max:100000000',
            'request_key' => 'required|uuid']);
        $this->finance->reportCash($order, $driver->user_uuid, $driver->uuid, $input);
        return $this->json(['recorded' => true]);
    }

    #[SkipAuthorizationCheck]
    public function upload(Request $request)
    {
        $driver = $this->driver();
        $input = $request->validate(['bank_uuid' => 'required|uuid', 'claimed_cents' => 'required|integer|min:1|max:100000000',
            'image' => 'required|string|max:14680064']);
        return $this->json(['uuid' => $this->receipts->upload($driver->company_uuid, $driver->uuid, $driver->user_uuid, $input)]);
    }

    #[SkipAuthorizationCheck]
    public function image(string $id)
    {
        abort_unless(\Illuminate\Support\Str::isUuid($id), 404);
        $driver = DriverToken::driver() ? $this->driver() : null;
        $company = $driver ? $driver->company_uuid : $this->admin()->company_uuid;
        $receipt = $this->receipts->query($company, $driver?->uuid)->where('uuid', $id)->firstOrFail();
        $disk = Storage::disk(MandaditosPaymentReceipts::DISK);
        abort_unless($disk->exists($receipt->uuid.'.png'), 404);
        $response = ['uri' => 'data:image/png;base64,'.base64_encode($disk->get($receipt->uuid.'.png'))];
        if (!$driver && $receipt->status === 'pending') {
            $reading = app(MandaditosReceiptReader::class)->read($disk->path($receipt->uuid.'.png'));
            if ($reading) {
                $account = $this->finance->account($company, $receipt->bank_uuid, false);
                $reading['matches'] = $account && $reading['destination'] === $account['destination'] &&
                    $reading['amount_cents'] === (int) $receipt->claimed_cents;
            }
            $response['reading'] = $reading;
        }
        return $this->json($response);
    }

    #[SkipAuthorizationCheck]
    public function review(Request $request, string $id)
    {
        $admin = $this->admin();
        $input = $request->validate([
            'action' => 'required|in:review,reject,confirm',
            'verified_cents' => 'required_if:action,review|integer|min:1|max:100000000',
            'destination' => 'required_if:action,review|string|max:18',
            'bank_reference' => 'required_if:action,confirm|string|max:120',
            'bank_credit_verified' => 'accepted_if:action,confirm',
            'note' => 'required_if:action,reject|string|max:500',
        ]);
        return $this->json(['receipt' => $this->receipts->review($admin->company_uuid, $id, $admin->uuid, $input)]);
    }

    #[SkipAuthorizationCheck]
    public function correct(Request $request, string $id)
    {
        $admin = $this->admin();
        $driver = Driver::where('company_uuid', $admin->company_uuid)->where(fn ($q) => $q->whereKey($id)->orWhere('public_id', $id))->firstOrFail();
        $input = $request->validate(['delta_cents' => 'required|integer|between:-100000000,100000000|not_in:0', 'reason' => 'required|string|max:500',
            'request_key' => 'required|uuid']);
        return $this->json(['movement' => $this->finance->correct($admin->company_uuid, $driver->uuid, $admin->uuid, $input)]);
    }
}
