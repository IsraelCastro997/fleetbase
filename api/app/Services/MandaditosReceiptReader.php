<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class MandaditosReceiptReader
{
    public function read(string $image): ?array
    {
        if (PHP_OS_FAMILY !== 'Windows') return null;
        $system = getenv('SystemRoot');
        if (!$system) return null;
        $binary = $system.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
        $image = realpath($image);
        $script = realpath(base_path('scripts/ocr/windows-receipt.ps1'));
        if (!is_file($binary) || !$image || !$script) return null;

        try {
            $process = new Process([$binary, '-NoProfile', '-NonInteractive', '-File', $script, '-Image', $image]);
            $process->setTimeout(8)->run();
            return $process->isSuccessful() ? $this->parse($process->getOutput()) : null;
        } catch (\Throwable) {
            // Review remains available with manual transcription. Never log OCR or bank data.
            return null;
        }
    }

    public function parse(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        preg_match_all('/^\h*(?:importe|monto|total)\h*:?\h*\$?\h*(\d{1,7})\h*\.\h*([0-9o]{2})(?:\h+MXN)?\h*$/imu', $text, $amounts, PREG_SET_ORDER);
        preg_match_all('/^\h*(?:CLABE(?:\h+destino)?|cuenta\h+destino|tarjeta)\h*:?\h*((?:\d[\h-]*){16,18})\h*$/imu', $text, $accounts, PREG_SET_ORDER);
        $cents = array_values(array_unique(array_map(fn ($match) => (int) $match[1] * 100 + (int) str_ireplace('o', '0', $match[2]), $amounts)));
        $destinations = array_values(array_unique(array_filter(array_map(fn ($match) => preg_replace('/\D/', '', $match[1]), $accounts),
            fn ($digits) => in_array(strlen($digits), [16, 18], true))));
        return ['amount_cents' => count($cents) === 1 ? $cents[0] : null, 'destination' => count($destinations) === 1 ? $destinations[0] : null];
    }
}
