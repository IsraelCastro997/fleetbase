<?php

namespace App\Http\Controllers\Concerns;

use App\Services\MandaditosLogistics;
use Fleetbase\FleetOps\Models\OrderConfig;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;

trait UsesMandaditosTransaction
{
    public function callAction($method, $parameters)
    {
        $company = session('company');
        if (request()->isMethodSafe() || !$company ||
            !OrderConfig::where('company_uuid', $company)->where('key', 'mandaditos')->exists()) {
            return parent::callAction($method, $parameters);
        }
        try {
            return app(MandaditosLogistics::class)->atomic($company, fn () => parent::callAction($method, $parameters));
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 3819 && str_contains($e->getMessage(), 'mandaditos_rate_before_')) {
                return response()->json(['error' => 'Confirma la cotización vigente antes de continuar.'], 409);
            }
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true) ||
                ((int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'mandaditos_active_driver'))) {
                return response()->json(['error' => 'Assignment conflict. Refresh before retrying.'], 409);
            }
            throw $e;
        }
    }
}
