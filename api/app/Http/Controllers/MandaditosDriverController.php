<?php

namespace App\Http\Controllers;

use App\Services\MandaditosDriverDocuments;
use App\Services\MandaditosDriverRegistration;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\Utils;
use Illuminate\Http\Request;

class MandaditosDriverController extends \Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverController
{
    use Concerns\UsesMandaditosTransaction;

    public function track(string $id, Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0',
        ]);
        $response = parent::track($id, $request);
        if (!$response instanceof \Symfony\Component\HttpFoundation\Response || $response->getStatusCode() < 400) {
            $driver = $this->findDriver($id);
            if (app(MandaditosDriverDocuments::class)->appliesTo($driver)) {
                app(\App\Services\MandaditosDeliverySignals::class)->position($driver, $request->has('accuracy') ? (float) $request->input('accuracy') : null);
            }
        }
        return $response;
    }

    public function toggleOnline(string $id, Request $request)
    {
        $driver = $this->findDriver($id);
        $online = $request->input('online');
        $goingOnline = $online === null ? !$driver->online : Utils::castBoolean($online);
        if (app(MandaditosDriverDocuments::class)->appliesTo($driver)) {
            if ($actor = DriverToken::driver()) {
                abort_unless($actor->uuid === $driver->uuid, 403);
            }
            if ($goingOnline && (!$driver->mandaditos_approved_at || $driver->status !== 'available')) {
                return response()->apiError('La cuenta aún no está habilitada para recibir pedidos.', 403, ['code' => 'documents_pending']);
            }
        }
        return parent::toggleOnline($id, $request);
    }

    protected function driverInputFromRequest(Request $request, ?string $companyUuid = null): array
    {
        $input = parent::driverInputFromRequest($request, $companyUuid);
        $company = $companyUuid ?? session('company');
        if (is_string($company) && app(MandaditosDriverRegistration::class)->appliesTo($company)) {
            unset($input['status'], $input['online'], $input['current_job_uuid'], $input['current_status']);
        }
        return $input;
    }
}
