<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverInbox;
use App\Notifications\MandaditosDebtNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class MandaditosFinanceCalendar
{
    public function __construct(private MandaditosFinance $finance) {}

    private function debts(string $company, string $driver, CarbonImmutable $now): array
    {
        $query = $this->finance->movements($company, $driver)->where('created_at', '<=', $now->utc());
        $credits = abs((int) (clone $query)->where('debt_cents', '<', 0)->sum('debt_cents'));
        $open = [];
        foreach ($query->where('debt_cents', '>', 0)->orderBy('created_at')->orderBy('id')->get() as $row) {
            $used = min($credits, (int) $row->debt_cents);
            $credits -= $used;
            if ($used < (int) $row->debt_cents) {
                $open[] = ['id' => $row->id, 'cents' => (int) $row->debt_cents - $used,
                    'date' => CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone(MandaditosFinance::ZONE)->startOfDay()];
            }
        }
        return $open;
    }

    public function refreshBlock(string $company, string $driver, CarbonImmutable $now, bool $sendNotices = false): void
    {
        $local = $now->setTimezone(MandaditosFinance::ZONE);
        $policy = $this->finance->policy($company);
        $debts = $this->debts($company, $driver, $now);
        $blocked = false;
        foreach ($debts as $debt) {
            $date = $debt['date'];
            if (isset($policy['block_at']) && $local->gte($date->addDays(3)->setTimeFromTimeString($policy['block_at']))) {
                $blocked = true;
            }
            if (!$sendNotices) continue;
            foreach (['day_one_at' => 1, 'day_two_at' => 2] as $field => $day) {
                if (isset($policy[$field]) && $local->isSameDay($date->addDays($day)) &&
                    $local->gte($date->addDays($day)->setTimeFromTimeString($policy[$field]))) {
                    $this->notice($company, $driver, 'reminder-'.$day.':'.$date->toDateString(), 'reminder_'.$day, $now, [
                        'balance_cents' => $this->finance->balance($company, $driver),
                        'account_uuid' => $this->finance->settings($company)?->primary_account_uuid,
                    ]);
                }
            }
        }
        Driver::withoutGlobalScopes()->where('company_uuid', $company)->whereKey($driver)->where('mandaditos_finance_blocked', '!=', $blocked)
            ->update(['mandaditos_finance_blocked' => $blocked]);
    }

    private function notice(string $company, string $driver, string $key, string $kind, CarbonImmutable $now, array $data): void
    {
        DB::table('mandaditos_finance_notices')->insertOrIgnore([
            'company_uuid' => $company, 'driver_uuid' => $driver, 'key' => $key, 'kind' => $kind,
            'snapshot' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => $now->utc(),
        ]);
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'mandaditos:'.$company.':'.$driver.':'.$key)->toString();
        DB::afterCommit(function () use ($company, $driver, $kind, $data, $id) {
            $recipient = Driver::withoutGlobalScopes()->where('company_uuid', $company)->whereKey($driver)->whereNull('deleted_at')->first();
            if (!$recipient) return;
            $notice = new MandaditosDebtNotice($kind, $data['balance_cents']);
            $notice->id = $id;
            DriverInbox::store($recipient, $notice);
        });
    }

    public function tick(string $company, CarbonImmutable $now): void
    {
        app(MandaditosLogistics::class)->atomic($company, function () use ($company, $now) {
            $local = $now->setTimezone(MandaditosFinance::ZONE);
            $day = $local->subDay()->startOfDay();
            $end = $day->addDay()->utc();
            $date = $day->toDateString();
            $drivers = $this->finance->movements($company)->select('driver_uuid')->distinct()->pluck('driver_uuid');
            $details = [];
            foreach ($drivers as $driver) {
                $this->refreshBlock($company, $driver, $now, true);
                $ledger = $this->finance->movements($company, $driver);
                $balance = (int) (clone $ledger)->where('created_at', '<', $end)->sum('debt_cents');
                $deliveries = (clone $ledger)->where('kind', 'delivery')->where('created_at', '>=', $day->utc())
                    ->where('created_at', '<', $end)->get();
                if ($deliveries->isEmpty() && !$balance) continue;
                $details[] = ['driver_uuid' => $driver, 'orders' => $deliveries->count(), 'balance_cents' => $balance,
                    'earnings_cents' => $deliveries->contains(fn ($row) => $row->earnings_cents === null) ? null : (int) $deliveries->sum('earnings_cents')];
                if ($balance > 0) {
                    $this->notice($company, $driver, 'closing:'.$date, 'closing', $now, [
                        'balance_cents' => $balance, 'account_uuid' => $this->finance->settings($company)?->primary_account_uuid,
                    ]);
                }
            }
            DB::table('mandaditos_finance_closures')->insertOrIgnore([
                'company_uuid' => $company, 'business_date' => $date, 'created_at' => $now->utc(),
                'snapshot' => json_encode(['currency' => 'MXN', 'drivers' => $details, 'orders' => array_sum(array_column($details, 'orders')),
                    'receivable_cents' => array_sum(array_column($details, 'balance_cents'))], JSON_THROW_ON_ERROR),
            ]);
        });
    }
}
