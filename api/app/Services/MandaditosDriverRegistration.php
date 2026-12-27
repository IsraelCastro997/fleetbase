<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\OrderConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class MandaditosDriverRegistration
{
    public const TIME_ZONE = 'America/Mexico_City';

    public function appliesTo(string $company): bool
    {
        return OrderConfig::where('company_uuid', $company)->where('key', 'mandaditos')->exists();
    }

    public static function terms(): array
    {
        return [
            'version' => '2026-12-17.1',
            'text' => 'Acepto realizar los mandados bajo mi propia responsabilidad. Confirmo que los datos y documentos que proporciono para mi registro son correctos.',
        ];
    }

    public function store(Driver $driver, array $profile): void
    {
        $driver->getConnection()->table('mandaditos_driver_registrations')->insert([
            'driver_uuid' => $driver->uuid,
            'company_uuid' => $driver->company_uuid,
            'profile' => json_encode($profile, JSON_THROW_ON_ERROR),
        ]);
    }

    public function profile(Driver $driver): ?array
    {
        $profile = $driver->getConnection()->table('mandaditos_driver_registrations')
            ->where('company_uuid', $driver->company_uuid)->where('driver_uuid', $driver->uuid)->value('profile');
        return $profile === null ? null : json_decode($profile, true, 512, JSON_THROW_ON_ERROR);
    }

    public function validate(Request $request): array
    {
        $today = Carbon::today(self::TIME_ZONE);
        $profile = $request->validate([
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before:'.$today->toDateString()],
            'vehicle_type' => ['required', Rule::in(['motorcycle', 'bicycle'])],
            'emergency_name' => ['required', 'string', 'max:180'],
            'emergency_phone' => ['required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/D'],
            'terms_accepted' => ['accepted'],
            'terms_version' => ['required', Rule::in([self::terms()['version']])],
        ]);

        return [
            'date_of_birth' => $profile['date_of_birth'],
            'vehicle_type' => $profile['vehicle_type'],
            'emergency_name' => $profile['emergency_name'],
            'emergency_phone' => $profile['emergency_phone'],
            'requires_guardian' => Carbon::parse($profile['date_of_birth'], self::TIME_ZONE)->addYearsNoOverflow(18)->gt($today),
            'terms_version' => $profile['terms_version'],
            'terms_accepted_at' => now()->toISOString(),
        ];
    }
}
