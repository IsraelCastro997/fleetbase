<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MandaditosFinance
{
    public const ZONE = 'America/Mexico_City';
    public const DELIVERY_DEBT = 500;

    public function movements(string $company, ?string $driver = null)
    {
        return DB::table('mandaditos_finance_movements')->where('company_uuid', $company)
            ->when($driver, fn ($query) => $query->where('driver_uuid', $driver));
    }

    public function settings(string $company): ?object
    {
        return DB::table('mandaditos_finance_settings')->where('company_uuid', $company)->first();
    }

    public function policy(string $company): array
    {
        return json_decode($this->settings($company)?->policy ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    }

    public function earnings(?int $rate, array $policy): ?int
    {
        return $rate !== null && isset($policy['earnings_basis_points'])
            ? intdiv($rate * $policy['earnings_basis_points'], 10000) : null;
    }

    public function completed(Order $order): void
    {
        abort_unless($order->driver_assigned_uuid && $order->getConnection()->transactionLevel() > 0, 409, 'La entrega requiere repartidor y transacción.');
        $db = $order->getConnection();
        $key = 'delivery:'.$order->uuid;
        $movements = $db->table('mandaditos_finance_movements')->where('company_uuid', $order->company_uuid)->where('order_uuid', $order->uuid);
        if ((clone $movements)->where('key', $key)->exists()) {
            return;
        }
        $quote = $db->table('mandaditos_rate_events')->where('company_uuid', $order->company_uuid)
            ->where('order_uuid', $order->uuid)->where('action', 'confirmed')->orderByDesc('id')->first();
        $report = (clone $movements)->where('kind', 'cash_report')->orderByDesc('id')->first();
        $policy = json_decode($quote?->snapshot ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $rate = $quote ? (int) $quote->amount_cents : null;
        $db->table('mandaditos_finance_movements')->insert([
            'company_uuid' => $order->company_uuid, 'driver_uuid' => $order->driver_assigned_uuid, 'order_uuid' => $order->uuid,
            'actor_uuid' => session('user'), 'key' => $key, 'kind' => 'delivery', 'debt_cents' => self::DELIVERY_DEBT,
            'rate_cents' => $rate, 'products_cents' => $report?->products_cents, 'cash_cents' => $report?->cash_cents,
            'earnings_cents' => $this->earnings($rate, $policy),
            'details' => json_encode(['rate_event_id' => $quote?->id, 'cash_report_id' => $report?->id,
                'earnings_basis_points' => $policy['earnings_basis_points'] ?? null,
                'finance_policy_version' => $policy['finance_policy_version'] ?? null], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function reportCash(Order $order, string $actor, string $driver, array $input): void
    {
        app(MandaditosLogistics::class)->atomic($order->company_uuid, function () use ($order, $actor, $driver, $input) {
            $order->refresh();
            abort_unless($order->driver_assigned_uuid === $driver, 404);
            $key = 'cash:'.$order->uuid.':'.$input['request_key'];
            $query = $this->movements($order->company_uuid, $driver);
            $prior = (clone $query)->where('key', $key)->first();
            if ($prior) {
                abort_unless((int) $prior->products_cents === (int) $input['products_cents'] &&
                    (int) $prior->cash_cents === (int) $input['cash_cents'], 409, 'La clave ya se utilizó.');
                return;
            }
            abort_unless(in_array($order->status, ['shopping', 'purchased', 'enroute'], true), 409, 'El pedido está fuera del periodo de registro de efectivo.');
            DB::table('mandaditos_finance_movements')->insert([
                'company_uuid' => $order->company_uuid, 'driver_uuid' => $driver, 'order_uuid' => $order->uuid,
                'actor_uuid' => $actor, 'key' => $key, 'kind' => 'cash_report', 'products_cents' => (int) $input['products_cents'],
                'cash_cents' => (int) $input['cash_cents'], 'created_at' => now(),
            ]);
        });
    }

    public function balance(string $company, string $driver): int
    {
        return (int) $this->movements($company, $driver)->sum('debt_cents');
    }

    public function correct(string $company, string $driver, string $actor, array $input): object
    {
        return app(MandaditosLogistics::class)->atomic($company, function () use ($company, $driver, $actor, $input) {
            $key = 'correction:'.$driver.':'.$input['request_key'];
            $delta = (int) $input['delta_cents'];
            $prior = $this->movements($company, $driver)->where('key', $key)->first();
            if ($prior) {
                $details = json_decode($prior->details, true, flags: JSON_THROW_ON_ERROR);
                abort_unless((int) $prior->debt_cents === $delta && $details['reason'] === $input['reason'] && $prior->actor_uuid === $actor, 409);
                return $prior;
            }
            $before = $this->balance($company, $driver);
            abort_if($before + $delta < 0, 422, 'La corrección dejaría un saldo negativo.');
            DB::table('mandaditos_finance_movements')->insert([
                'company_uuid' => $company, 'driver_uuid' => $driver, 'actor_uuid' => $actor,
                'key' => $key, 'kind' => 'correction', 'debt_cents' => $delta,
                'details' => json_encode(['before_cents' => $before, 'after_cents' => $before + $delta, 'reason' => $input['reason']], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            app(MandaditosFinanceCalendar::class)->refreshBlock($company, $driver, CarbonImmutable::now());
            return $this->movements($company, $driver)->where('key', $key)->first();
        });
    }

    public function account(string $company, ?string $id = null, bool $activeOnly = true): ?array
    {
        $id ??= $this->settings($company)?->primary_account_uuid;
        if (!$id) return null;
        $row = DB::table('mandaditos_bank_accounts')->where('company_uuid', $company)->where('uuid', $id)
            ->when($activeOnly, fn ($q) => $q->where('active', true))->first();
        return $row ? ['uuid' => $row->uuid, 'bank' => $row->bank, 'holder' => $row->holder,
            'destination' => Crypt::decryptString($row->encrypted_destination), 'active' => (bool) $row->active] : null;
    }

    public function bankChange(string $company, string $actor, array $input): string
    {
        return app(MandaditosLogistics::class)->atomic($company, function () use ($company, $actor, $input) {
            if (!isset($input['account_uuid'])) {
                $id = Str::uuid()->toString();
                DB::table('mandaditos_bank_accounts')->insert([
                    'uuid' => $id, 'company_uuid' => $company, 'bank' => $input['bank'], 'holder' => $input['holder'],
                    'encrypted_destination' => Crypt::encryptString($input['destination']), 'actor_uuid' => $actor, 'created_at' => now(),
                ]);
                return $id;
            }
            $id = $input['account_uuid'];
            $account = $this->account($company, $id, false);
            abort_unless($account, 404);
            if ($input['action'] === 'primary') {
                abort_unless($account['active'], 409, 'La cuenta debe estar activa.');
                DB::table('mandaditos_finance_settings')->updateOrInsert(['company_uuid' => $company], [
                    'primary_account_uuid' => $id, 'actor_uuid' => $actor, 'updated_at' => now(),
                ]);
            } else {
                $active = $input['action'] === 'activate';
                DB::table('mandaditos_bank_accounts')->where('company_uuid', $company)->where('uuid', $id)->update(['active' => $active]);
                if (!$active && $this->settings($company)?->primary_account_uuid === $id) {
                    DB::table('mandaditos_finance_settings')->where('company_uuid', $company)->update([
                        'primary_account_uuid' => null, 'actor_uuid' => $actor, 'updated_at' => now(),
                    ]);
                }
            }
            return $id;
        });
    }
}
