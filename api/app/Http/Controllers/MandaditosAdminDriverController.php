<?php

namespace App\Http\Controllers;

use App\Services\MandaditosDriverDocuments;
use App\Services\MandaditosDriverRegistration;
use Fleetbase\Attributes\SkipAuthorizationCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MandaditosAdminDriverController extends \Fleetbase\FleetOps\Http\Controllers\Internal\v1\DriverController
{
    use Concerns\UsesMandaditosTransaction;

    public function updateRecord(Request $request, string $id)
    {
        $input = $request->input('driver');
        if (is_array($input) && ($input['status'] ?? null) === 'inactive' &&
            app(MandaditosDriverDocuments::class)->appliesTo($this->findDriver($id))) {
            $input['online'] = false;
            $request->merge(['driver' => $input]);
        }
        return parent::updateRecord($request, $id);
    }

    #[SkipAuthorizationCheck]
    public function documents(string $id): JsonResponse
    {
        $driver = $this->findDriver($id);
        $documents = app(MandaditosDriverDocuments::class);
        if (!$documents->appliesTo($driver)) return parent::documents($id);
        $documents->authorizeReviewer($driver);
        return response()->json($documents->payload($driver) + ['registration' => app(MandaditosDriverRegistration::class)->profile($driver)])
            ->header('Cache-Control', 'private, no-store');
    }

    #[SkipAuthorizationCheck]
    public function reviewDocument(Request $request, string $id): JsonResponse
    {
        $driver = $this->findDriver($id);
        $documents = app(MandaditosDriverDocuments::class);
        if (!$documents->appliesTo($driver)) return parent::reviewDocument($request, $id);
        return response()->json($documents->review($driver, $request));
    }
}
