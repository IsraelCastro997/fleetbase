<?php

namespace App\Console\Commands;

use App\Services\MandaditosFinanceCalendar;
use Fleetbase\FleetOps\Models\OrderConfig;
use Illuminate\Console\Command;
use Carbon\CarbonImmutable;

class SettleMandaditosFinance extends Command
{
    protected $signature = 'mandaditos:finance-tick';
    protected $description = 'Close the previous local business day and process Mandaditos debt notices and restrictions.';

    public function handle(MandaditosFinanceCalendar $calendar): int
    {
        $now = CarbonImmutable::now();
        OrderConfig::withoutGlobalScopes()->where('key', 'mandaditos')->whereNull('deleted_at')->distinct()->pluck('company_uuid')
            ->each(fn ($company) => $calendar->tick($company, $now));
        return self::SUCCESS;
    }
}
