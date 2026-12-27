<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class MandaditosDebtNotice extends Notification
{
    public function __construct(private string $kind, private int $balance) {}

    public function toArray(?object $driver): array
    {
        $title = match ($this->kind) {
            'reminder_1' => 'Primer recordatorio de deuda',
            'reminder_2' => 'Segundo recordatorio de deuda',
            default => 'Saldo Mandaditos al cierre',
        };
        $amount = intdiv($this->balance, 100).'.'.str_pad((string) ($this->balance % 100), 2, '0', STR_PAD_LEFT);
        $body = 'Saldo pendiente $'.$amount.' MXN. Consulta Ganancias y deuda en Navigator.';
        if ($this->kind === 'reminder_2') {
            $body .= ' La deuda vencida restringirá los pedidos.';
        }
        return ['type' => 'mandaditos_debt_'.$this->kind, 'title' => $title, 'body' => $body];
    }
}
