<?php

namespace App\Http\Controllers;

use App\Services\MandaditosDriverRegistration;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverOnboardController;
use Fleetbase\FleetOps\Http\Resources\v1\Driver as DriverResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MandaditosDriverOnboardController extends DriverOnboardController
{
    public function join(string $code)
    {
        $response = parent::join($code);
        $company = $this->signUpCompany($code);
        if ($company && app(MandaditosDriverRegistration::class)->appliesTo($company->uuid)) {
            $payload = $response->getData(true);
            $payload['onboarding']['mandaditos_terms'] = MandaditosDriverRegistration::terms();
            $response->setData($payload);
        }
        return $response;
    }

    public function create(Request $request)
    {
        $company = $this->signUpCompany($request->input('join_code'));
        $registration = app(MandaditosDriverRegistration::class);
        if (!$company || !$registration->appliesTo($company->uuid)) {
            return parent::create($request);
        }

        $details = $registration->validate($request);
        return DB::transaction(function () use ($request, $details, $registration) {
            $result = parent::create($request);
            if ($result instanceof DriverResource) {
                $driver = $result->resource;
                $storedDriver = $driver->newQuery()->whereKey($driver->getKey())->firstOrFail();
                $storedDriver->forceFill([
                    'status' => 'pending',
                    'online' => false,
                ])->saveQuietly();
                $driver->status = $storedDriver->status;
                $driver->online = $storedDriver->online;
                $registration->store($storedDriver, $details);
                $storedDriver->invalidateApiCache();
            }
            return $result;
        });
    }
}
