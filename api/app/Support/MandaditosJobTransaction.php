<?php

namespace App\Support;

use App\Services\MandaditosLogistics;
use Fleetbase\FleetOps\Jobs\ProcessAllocationJob;

class MandaditosJobTransaction
{
    public function handle($job, $next)
    {
        if ($job instanceof ProcessAllocationJob) {
            $company = (new \ReflectionProperty(ProcessAllocationJob::class, 'companyUuid'))->getValue($job);
            if (\Fleetbase\FleetOps\Models\OrderConfig::withoutGlobalScopes()
                ->where('company_uuid', $company)->where('key', 'mandaditos')->exists()) {
                return app(MandaditosLogistics::class)->atomic($company, fn () => $next($job));
            }
        }
        return $next($job);
    }
}
