<?php

namespace App\Http\Controllers;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\CustomerController;

class MandaditosCustomerController extends CustomerController
{
    public function dispatchOrder(string $id)
    {
        if ($this->ownedOrder($id)?->type === 'mandaditos') {
            return response()->apiError('El despacho de Mandaditos requiere confirmación y autorización.', 403);
        }
        return parent::dispatchOrder($id);
    }
}
