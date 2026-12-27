<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Support\DriverDocuments;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MandaditosDriverDocuments
{
    public const DISK = 'mandaditos_driver_documents';

    public function appliesTo(Driver $driver): bool
    {
        return OrderConfig::where('company_uuid', $driver->company_uuid)->where('key', 'mandaditos')->exists();
    }

    public function authorize(Driver $driver): void
    {
        abort_unless(session('user') && session('company') === $driver->company_uuid, 404);
        if ($actor = DriverToken::driver()) {
            abort_unless($actor->uuid === $driver->uuid && $actor->user_uuid === session('user'), 403);
            return;
        }
        $this->authorizeReviewer($driver);
    }

    public function authorizeReviewer(Driver $driver): void
    {
        abort_unless(session('company') === $driver->company_uuid && session('user'), 404);
        abort_if(DriverToken::driver(), 403);
        $user = User::withoutGlobalScopes()->whereKey(session('user'))
            ->where('company_uuid', $driver->company_uuid)->whereNull('deleted_at')->first();
        abort_unless($user?->isAdmin(), 403);
    }

    public function requirements(Driver $driver): array
    {
        $profile = app(MandaditosDriverRegistration::class)->profile($driver);
        if (!$profile) {
            return DriverDocuments::requirements($driver);
        }
        $names = ['Selfie', 'Fotografía del vehículo', 'INE'];
        if (data_get($profile, 'requires_guardian')) {
            array_push($names, 'Carta responsiva del tutor', 'INE del tutor');
        }
        return array_map(fn ($name) => ['key' => DriverDocuments::key($name), 'name' => $name], $names);
    }

    public function payload(Driver $driver): array
    {
        $files = DriverDocuments::files($driver)->filter(fn (File $file) => $file->disk === self::DISK);
        $documents = array_map(function ($requirement) use ($files) {
            $file = $files->get($requirement['key']);
            return $requirement + [
                'status' => $file ? DriverDocuments::statusOf($file) : DriverDocuments::MISSING,
                'note' => data_get($file?->meta, 'review_note'),
                'reviewed_at' => data_get($file?->meta, 'reviewed_at'),
                'reviewed_by' => data_get($file?->meta, 'reviewed_by_name'),
                'submitted_at' => $file?->created_at?->toISOString(),
                'file' => $file ? $file->only(['url', 'original_filename', 'content_type', 'file_size']) + ['id' => $file->public_id] : null,
            ];
        }, $this->requirements($driver));
        return ['documents' => $documents, 'summary' => DriverDocuments::summary($driver, $documents), 'status' => $driver->status];
    }

    public function review(Driver $driver, Request $request): array
    {
        $this->authorizeReviewer($driver);
        $input = $request->validate([
            'document' => 'required|string|max:180',
            'decision' => 'required|in:approved,rejected',
            'note' => 'required_if:decision,rejected|nullable|string|max:500',
        ]);
        $driver = $driver->newQuery()->whereKey($driver->uuid)->lockForUpdate()->firstOrFail();
        $key = DriverDocuments::key($input['document']);
        $required = collect($this->requirements($driver))->contains('key', $key);
        $file = $required ? DriverDocuments::files($driver)->get($key) : null;
        abort_unless($file?->disk === self::DISK, 404);

        $file->meta = array_merge((array) $file->meta, [
            'status' => $input['decision'],
            'review_note' => $input['note'] ?? null,
            'reviewed_at' => now()->toISOString(),
            'reviewed_by' => session('user'),
        ]);
        $file->save();

        $payload = $this->payload($driver);
        $registered = data_get(app(MandaditosDriverRegistration::class)->profile($driver), 'terms_accepted_at');
        $complete = $payload['summary']['required'] > 0 && $payload['summary']['complete'];
        if ($registered && $complete) {
            $driver->mandaditos_approved_at ??= now();
            if (in_array($driver->status, ['pending', 'rejected'], true)) {
                $driver->status = 'available';
            }
        } elseif ($registered) {
            $driver->mandaditos_approved_at = null;
            if (!in_array($driver->status, ['inactive', 'blocked'], true)) {
                $driver->status = $input['decision'] === DriverDocuments::REJECTED ? 'rejected' : 'pending';
            }
            $driver->online = false;
        }
        $driver->saveQuietly();
        $driver->getConnection()->afterCommit(fn () => $driver->invalidateApiCache());
        return $this->payload($driver);
    }

    public function submit(Driver $driver, Request $request): void
    {
        $this->authorize($driver);
        $input = $request->validate(['document' => 'required|string|max:180', 'data' => 'required|string']);
        $requirement = collect($this->requirements($driver))->firstWhere('key', DriverDocuments::key($input['document']));
        if (!$requirement) {
            throw ValidationException::withMessages(['document' => 'Este documento no forma parte del expediente.']);
        }
        $base64 = preg_replace('#^data:image/(?:jpeg|png);base64,#i', '', $input['data']);
        $bytes = app(MandaditosEvidence::class)->image($base64);
        $path = Str::uuid()->toString().'.png';
        $storage = Storage::disk(self::DISK);
        $committed = false;

        try {
            $driver->getConnection()->transaction(function () use ($driver, $requirement, $storage, $path, $bytes, &$committed) {
                $driver = $driver->newQuery()->whereKey($driver->uuid)->lockForUpdate()->firstOrFail();
                $existing = DriverDocuments::files($driver)->get($requirement['key']);
                abort_if($existing && DriverDocuments::statusOf($existing) === DriverDocuments::APPROVED, 409);

                $storage->put($path, $bytes, 'private');
                $file = new File();
                $file->forceFill([
                    'company_uuid' => $driver->company_uuid,
                    'subject_uuid' => $driver->uuid,
                    'subject_type' => Driver::class,
                    'uploader_uuid' => session('user'),
                    'disk' => self::DISK,
                    'path' => $path,
                    'original_filename' => $requirement['key'].'.png',
                    'content_type' => 'image/png',
                    'file_size' => strlen($bytes),
                    'type' => DriverDocuments::FILE_TYPE,
                    'meta' => [
                        'document_key' => $requirement['key'],
                        'document_name' => $requirement['name'],
                        'status' => DriverDocuments::SUBMITTED,
                    ],
                ])->save();

                $existing?->delete();
                if ($driver->status === 'rejected') {
                    $driver->forceFill(['status' => 'pending'])->saveQuietly();
                    $driver->getConnection()->afterCommit(fn () => $driver->invalidateApiCache());
                }
                $driver->getConnection()->afterCommit(function () use (&$committed, $storage, $existing) {
                    $committed = true;
                    if ($existing?->disk === self::DISK) {
                        try {
                            $storage->delete($existing->path);
                        } catch (\Throwable $error) {
                            report($error);
                        }
                    }
                });
            });
        } finally {
            if (!$committed && $storage->exists($path)) {
                $storage->delete($path);
            }
        }
    }

    public function show(string $path, Request $request)
    {
        abort_unless(preg_match('/^[a-f0-9-]{36}\.png$/D', $path) && session('company'), 404);
        $file = File::where('company_uuid', session('company'))->where('disk', self::DISK)
            ->where('subject_type', Driver::class)->where('path', $path)->firstOrFail();
        $driver = Driver::where('company_uuid', $file->company_uuid)->whereKey($file->subject_uuid)->firstOrFail();
        $this->authorize($driver);

        $storage = Storage::disk(self::DISK);
        abort_unless($storage->exists($path), 404);
        if ($request->boolean('base64')) {
            return response()->json(['uri' => 'data:image/png;base64,'.base64_encode($storage->get($path))])
                ->header('Cache-Control', 'private, no-store');
        }
        return $storage->response($path, $file->original_filename, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
