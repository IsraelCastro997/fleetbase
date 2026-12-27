<?php

namespace App\Console\Commands;

use App\Services\MandaditosLogistics;
use App\Notifications\MandaditosUnacceptedOrder;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MandaditosAdminTick extends Command
{
    protected $signature = 'mandaditos:admin-tick';
    protected $description = 'Registra alertas administrativas de pedidos Mandaditos sin aceptar.';

    public function handle(): int
    {
        Order::withoutGlobalScopes()->where('type', 'mandaditos')->whereNull('deleted_at')
            ->where('dispatched', true)->where('started', false)
            ->whereNotIn('status', MandaditosLogistics::TERMINAL)->where('dispatched_at', '<=', now()->subMinutes(5))
            ->orderBy('uuid')->chunk(100, function ($orders) {
                foreach ($orders as $order) {
                    app(MandaditosLogistics::class)->atomic($order->company_uuid, function () use ($order) {
                        $order->refresh();
                        if ($order->started || !$order->dispatched || in_array($order->status, MandaditosLogistics::TERMINAL, true)) return;
                        $users = User::withoutGlobalScopes()->where('company_uuid', $order->company_uuid)
                            ->where('status', 'active')->whereNull('deleted_at')->get();
                        foreach ($users as $user) {
                            if (!$user->isAdmin()) continue;
                            $exists = DB::table('notifications')->where('notifiable_id', $user->uuid)
                                ->where('type', MandaditosUnacceptedOrder::class)->where('data->data->mandaditos_order_uuid', $order->uuid)->exists();
                            if (!$exists) $user->notify(new MandaditosUnacceptedOrder($order));
                        }
                    }, $order->getConnectionName());
                }
            });
        return self::SUCCESS;
    }
}
