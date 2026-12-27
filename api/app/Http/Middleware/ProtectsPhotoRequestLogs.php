<?php

namespace App\Http\Middleware;

use Fleetbase\Http\Middleware\LogApiRequests;

class ProtectsPhotoRequestLogs extends LogApiRequests
{
    protected function isExcludedUri($request): bool
    {
        // The proof records the actor and timestamp. Do not enqueue private
        // image payloads or include them in general API request logs.
        return $request->is('v1/orders/*/capture-photo', 'v1/orders/*/capture-photo/*', 'v1/drivers/*/documents', 'v1/onboard/driver', 'v1/onboard/request-code',
            'v1/mandaditos/finance*', 'int/v1/mandaditos/finance*', 'int/v1/mandaditos/conversations*')
            || parent::isExcludedUri($request);
    }
}
