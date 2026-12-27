<?php

namespace App\Http\Controllers;

use App\Services\MandaditosLogistics;
use App\Services\MandaditosRateCalculator;
use App\Services\MandaditosRates;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\User;
use Fleetbase\Attributes\SkipAuthorizationCheck;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MandaditosRateController extends Controller
{
    public function __construct(private MandaditosRates $rates) {}

    private function admin(): User
    {
        $user = User::withoutGlobalScopes()->whereKey(session('user'))->where('company_uuid', session('company'))
            ->whereNull('deleted_at')->first();
        abort_unless(!DriverToken::driver() && $user?->isAdmin(), 403);
        abort_unless(OrderConfig::where('company_uuid', $user->company_uuid)->where('key', 'mandaditos')->exists(), 404);
        return $user;
    }

    #[SkipAuthorizationCheck]
    public function rules(Request $request, MandaditosRateCalculator $calculator)
    {
        $admin = $this->admin();
        $query = DB::table('mandaditos_rate_rules')->where('company_uuid', $admin->company_uuid);
        if ($request->isMethod('GET')) {
            return response()->json(['rule' => $query->orderByDesc('version')->first()]);
        }
        $rules = $calculator->normalizeRules($request->all());
        return app(MandaditosLogistics::class)->atomic($admin->company_uuid, function () use ($query, $admin, $rules) {
            $latest = (clone $query)->orderByDesc('version')->first();
            if ($latest && json_decode($latest->rules, true, flags: JSON_THROW_ON_ERROR) == $rules) {
                return response()->json(['version' => $latest->version]);
            }
            $version = ($latest?->version ?? 0) + 1;
            DB::table('mandaditos_rate_rules')->insert([
                'company_uuid' => $admin->company_uuid, 'version' => $version, 'rules' => json_encode($rules, JSON_THROW_ON_ERROR),
                'actor_uuid' => $admin->uuid, 'created_at' => now(),
            ]);
            return response()->json(['version' => $version], 201);
        });
    }

    #[SkipAuthorizationCheck]
    public function register(Request $request)
    {
        $admin = $this->admin();
        $input = $request->validate(['contact_id' => 'required|string|max:80']);
        $contact = Contact::where('company_uuid', $admin->company_uuid)->where('type', 'customer')
            ->where(fn ($q) => $q->where('uuid', $input['contact_id'])->orWhere('public_id', $input['contact_id']))->firstOrFail();
        app(MandaditosLogistics::class)->atomic($admin->company_uuid, function () use ($admin, $contact) {
            DB::table('mandaditos_registered_businesses')->insertOrIgnore([
                'company_uuid' => $admin->company_uuid, 'contact_uuid' => $contact->uuid,
                'actor_uuid' => $admin->uuid, 'registered_at' => now(),
            ]);
        });
        return response()->json(['contact_id' => $contact->public_id]);
    }

    #[SkipAuthorizationCheck]
    public function order(Request $request, string $id)
    {
        $driver = DriverToken::driver();
        $actor = $driver ? $driver->user_uuid : $this->admin()->uuid;
        $order = Order::where('company_uuid', session('company'))->where('type', 'mandaditos')
            ->where(fn ($q) => $q->where('uuid', $id)->orWhere('public_id', $id))
            ->when($driver, fn ($q) => $q->where('driver_assigned_uuid', $driver->uuid))->firstOrFail();
        if ($request->isMethod('GET')) {
            $history = $this->rates->history($order);
            return response()->json($driver ? ['current' => isset($history[0]) ? array_intersect_key($history[0], array_flip(['id', 'action', 'amount_cents', 'currency'])) : null]
                : ['current' => $history[0] ?? null, 'history' => $history])
                ->header('Cache-Control', 'private, no-store');
        }
        $input = $request->validate([
            'action' => ['required', Rule::in($driver ? ['adjustment'] : ['quote', 'adjustment', 'confirmed', 'correction'])],
            'request_key' => 'required|string|max:80|alpha_dash:ascii',
            'expected_id' => 'required_if:action,confirmed,correction|integer|min:1',
            'facts' => 'array:products,wait_minutes,weight_grams,volume_cm3,fragile,urgent',
            'reference' => 'required_if:action,confirmed|string|max:180',
            'reason' => 'required_if:action,adjustment,correction|string|max:500',
            'amount_cents' => ['required_if:action,correction', 'integer', Rule::in(MandaditosRateCalculator::AMOUNTS)],
        ]);
        $result = $this->rates->change($order, $actor, $input, $driver?->uuid);
        return response()->json($driver ? array_intersect_key($result, array_flip(['id', 'action', 'amount_cents', 'currency'])) : $result);
    }
}

