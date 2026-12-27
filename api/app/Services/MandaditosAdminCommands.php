<?php

namespace App\Services;

use Fleetbase\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class MandaditosAdminCommands
{
    public function matches(string $body): bool
    {
        return (bool) preg_match('/^(RESUMEN|DEUDAS)(?:\s|$)/i', trim($body));
    }

    public function answer(string $company, string $phone, string $body): string
    {
        $key = 'mandaditos-command:'.$company.':'.hash('sha256', $phone);
        if (RateLimiter::tooManyAttempts($key, 5)) return 'Comando temporalmente bloqueado. Intenta más tarde.';
        RateLimiter::hit($key, 900);
        $authorized = (string) config('mandaditos_whatsapp.admin_phone');
        $hash = (string) config('mandaditos_whatsapp.admin_pin_hash');
        $user = User::withoutGlobalScopes()->where('company_uuid', $company)->whereNull('deleted_at')
            ->whereIn('phone', [$phone, '+'.$phone])->where('status', 'active')->first();
        $parts = preg_split('/\s+/', trim($body), 2);
        if ($authorized === '' || !hash_equals($authorized, $phone) || !$user?->isAdmin() ||
            $hash === '' || !isset($parts[1])) return 'Comando no autorizado.';
        try {
            if (!Hash::check($parts[1], $hash)) return 'Comando no autorizado.';
        } catch (\RuntimeException) {
            return 'Comando no autorizado.';
        }
        RateLimiter::clear($key);
        $today = now(MandaditosFinance::ZONE)->toDateString();
        $report = app(MandaditosReports::class)->overview($company, $today, $today);
        $money = fn ($cents) => '$'.intdiv((int) $cents, 100).'.'.str_pad((string) (abs((int) $cents) % 100), 2, '0', STR_PAD_LEFT);
        if (strtoupper($parts[0]) === 'RESUMEN') {
            return 'Resumen '.$today."\nEntregas: ".$report['orders']."\nGanancia conocida: ".$money($report['earnings_cents'])
                ."\nGanancias pendientes: ".$report['earnings_pending']."\nTotal a cobrar: ".$money($report['receivable_cents']);
        }
        return "Deudas actuales\n".$report['drivers']->filter(fn ($driver) => $driver['balance_cents'] > 0)
            ->map(fn ($driver) => $driver['name'].' · '.$money($driver['balance_cents']))->implode("\n");
    }
}
