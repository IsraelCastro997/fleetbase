<?php

namespace App\Http\Controllers;

use App\Services\MandaditosDriverDocuments;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverDocumentController;
use Illuminate\Http\Request;

class MandaditosDriverDocumentController extends DriverDocumentController
{
    public function index(string $id)
    {
        $driver = $this->ownDriver($id);
        $documents = app(MandaditosDriverDocuments::class);
        if ($driver && $documents->appliesTo($driver)) {
            $documents->authorize($driver);
            return response()->json($documents->payload($driver));
        }
        return parent::index($id);
    }

    public function store(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        $documents = app(MandaditosDriverDocuments::class);
        if (!$driver || !$documents->appliesTo($driver)) {
            return parent::store($id, $request);
        }
        $documents->submit($driver, $request);
        return response()->json($documents->payload($driver->refresh()), 201);
    }
}
