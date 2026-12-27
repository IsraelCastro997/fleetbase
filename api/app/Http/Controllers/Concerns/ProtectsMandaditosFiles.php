<?php

namespace App\Http\Controllers\Concerns;

use App\Services\MandaditosDriverDocuments;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\Models\File;

trait ProtectsMandaditosFiles
{
    public function callAction($method, $parameters)
    {
        $request = request();
        // Generic upload endpoints must never write into the evidence disk.
        abort_if(in_array($request->input('disk'), ['mandaditos_evidence', MandaditosDriverDocuments::DISK], true), 403);
        $id = $parameters['id'] ?? $request->query('file');
        if (is_string($id)) {
            $file = File::withoutGlobalScopes()->where(fn ($q) => $q->where('uuid', $id)->orWhere('public_id', $id))->first();
            abort_if($file?->disk === MandaditosDriverDocuments::DISK, 403);
            if ($file?->disk === 'mandaditos_evidence') {
                $proof = Proof::withoutGlobalScopes()->where('file_uuid', $file->uuid)->with('order')->firstOrFail();
                abort_unless($proof->order?->type === 'mandaditos', 404);
                app(\App\Services\MandaditosEvidence::class)->authorize($proof->order);
                // Only the purpose-specific read route may serve immutable proof files.
                abort(403, 'Use the authenticated order evidence endpoint.');
            }
        }
        return parent::callAction($method, $parameters);
    }
}
