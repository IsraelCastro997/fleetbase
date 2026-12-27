<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class MandaditosEvidence
{
    public function authorize(Order $order): void
    {
        abort_unless(session('user') && session('company') === $order->company_uuid, 404);
        $driver = DriverToken::driver();
        if ($driver) {
            abort_unless(DriverToken::ownsOrder($driver, $order), 403);
            return;
        }
        $user = User::withoutGlobalScopes()->whereKey(session('user'))->where('company_uuid', $order->company_uuid)->first();
        abort_unless($user && $user->isAdmin(), 403);
    }

    public function image(UploadedFile|string $input): string
    {
        $fail = fn () => throw ValidationException::withMessages(['photos' => 'Use a valid PNG or JPEG image, at most 10 MB and 4096 × 4096 pixels.']);
        if ($input instanceof UploadedFile) {
            if (!$input->isValid() || $input->getSize() > 10 * 1024 * 1024) { $fail(); }
            $bytes = file_get_contents($input->getRealPath());
        } else {
            if (strlen($input) > 14 * 1024 * 1024) { $fail(); }
            $bytes = base64_decode($input, true);
        }
        if (!is_string($bytes) || strlen($bytes) > 10 * 1024 * 1024) { $fail(); }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $size = @getimagesizefromstring($bytes);
        if (!in_array($mime, ['image/png', 'image/jpeg'], true) || !$size ||
            $size[0] < 1 || $size[1] < 1 || $size[0] > 4096 || $size[1] > 4096) { $fail(); }
        $decoded = @imagecreatefromstring($bytes);
        if ($decoded === false) { $fail(); }
        ob_start();
        imagepng($decoded);
        $clean = ob_get_clean();
        imagedestroy($decoded);
        if (!is_string($clean) || strlen($clean) > 10 * 1024 * 1024) { $fail(); }
        return $clean;
    }

    public function capture(Order $order, Request $request, ?string $subjectId): Proof
    {
        $this->authorize($order);
        abort_unless($subjectId === null || $subjectId === $order->public_id, 404);
        $request->validate(['photos' => 'required|array|min:1|max:3', 'data.activity_code' => 'required|in:purchased,completed']);
        $code = $request->input('data.activity_code');
        if (($code === 'purchased' && $order->status !== 'shopping') ||
            ($code === 'completed' && $order->status !== 'enroute')) {
            throw ValidationException::withMessages(['data.activity_code' => 'This evidence is not for the current activity.']);
        }
        $inputs = $request->file('photos') ?: $request->input('photos');
        $images = [];
        foreach ($inputs as $input) {
            if (!is_string($input) && !$input instanceof UploadedFile) {
                throw ValidationException::withMessages(['photos' => 'Invalid image input.']);
            }
            $images[] = $this->image($input);
        }
        $paths = [];
        try {
            foreach ($images as $bytes) {
                $proof = Proof::create(['company_uuid' => $order->company_uuid, 'order_uuid' => $order->uuid,
                    'subject_uuid' => $order->uuid, 'subject_type' => Order::class, 'raw_data' => null,
                    'remarks' => $code === 'purchased' ? 'Ticket de compra' : 'Evidencia de entrega',
                    'data' => ['activity_code' => $code, 'actor_uuid' => session('user'),
                        'driver_uuid' => $order->driver_assigned_uuid, 'captured_at' => now()->toIso8601String()]]);
                $path = $proof->public_id . '.png';
                Storage::disk('mandaditos_evidence')->put($path, $bytes, 'private');
                $paths[] = $path;
                app(MandaditosLogistics::class)->onRollback($order,
                    fn () => Storage::disk('mandaditos_evidence')->delete($path));
                $file = File::create(['company_uuid' => $order->company_uuid, 'uploader_uuid' => session('user'),
                    'disk' => 'mandaditos_evidence', 'path' => $path, 'original_filename' => $path,
                    'type' => 'photo', 'content_type' => 'image/png', 'file_size' => strlen($bytes)]);
                $proof->update(['file_uuid' => $file->uuid]);
            }
            return $proof->load('file');
        } catch (\Throwable $e) {
            foreach ($paths as $path) { Storage::disk('mandaditos_evidence')->delete($path); }
            throw $e;
        }
    }

    public function show(string $id)
    {
        abort_unless(preg_match('/^(proof_[a-zA-Z0-9]+)\.png$/D', $id, $matches), 404);
        $proof = Proof::where('company_uuid', session('company'))->where('public_id', $matches[1])->with(['file', 'order'])->firstOrFail();
        abort_unless($proof->order?->type === 'mandaditos' && $proof->file?->disk === 'mandaditos_evidence', 404);
        $this->authorize($proof->order);
        if (request()->boolean('base64')) {
            return response()->json(['uri'=>'data:image/png;base64,' . base64_encode(Storage::disk('mandaditos_evidence')->get($proof->file->path))])
                ->header('Cache-Control','private, no-store');
        }
        return Storage::disk('mandaditos_evidence')->response($proof->file->path, $id,
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => 'image/png']);
    }
}
