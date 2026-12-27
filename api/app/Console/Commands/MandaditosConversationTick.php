<?php

namespace App\Console\Commands;

use App\Services\MandaditosConversations;
use App\Services\MandaditosLogistics;
use App\Services\MandaditosWhatsAppTransport;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MandaditosConversationTick extends Command
{
    protected $signature = 'mandaditos:conversation-tick';
    protected $description = 'Procesa avisos persistidos y la salida de WhatsApp de Mandaditos.';

    public function handle(MandaditosConversations $service, MandaditosWhatsAppTransport $transport): int
    {
        app(\App\Services\MandaditosVoiceNotes::class)->process();
        DB::table('mandaditos_conversations')->orderBy('uuid')->chunk(100, function ($rows) use ($service) {
            foreach ($rows as $row) {
                app(MandaditosLogistics::class)->atomic($row->company_uuid, function () use ($row, $service) {
                    $row = DB::table('mandaditos_conversations')->where('uuid', $row->uuid)->first();
                    if ($row->paused) return;
                    if ($row->order_uuid && in_array($row->step, ['active', 'rating'], true)) {
                        $order = Order::withoutGlobalScopes()->where('company_uuid', $row->company_uuid)
                            ->whereKey($row->order_uuid)->whereNull('deleted_at')->first();
                        if (!$order) return;
                        $labels = ['started' => 'Tu repartidor va en camino a la tienda.', 'at_store' => 'El repartidor está en la tienda.',
                            'shopping' => 'Estamos comprando tus productos.', 'purchased' => 'La compra está realizada.',
                            'enroute' => 'Tu repartidor va hacia tu domicilio.', 'completed' => 'Pedido entregado. ¿Cómo estuvo el servicio? Responde 👍 o 👎.',
                            'canceled' => 'El pedido fue cancelado.', 'failed' => 'Hubo un problema con la entrega. Contacta a administración.'];
                        if (isset($labels[$order->status])) {
                            $text = 'Pedido '.$order->public_id.'. '.$labels[$order->status];
                            if ($order->status === 'enroute') {
                                $link = app(\App\Services\MandaditosDeliverySignals::class)->read($order)['tracking_url'];
                                if ($link) $text .= "\nSigue tu entrega: ".$link;
                            }
                            $service->reply($row, $text, 'status:'.$row->uuid.':'.$order->uuid.':'.$order->status);
                        }
                        $arrival = DB::table('mandaditos_delivery_signals')->where('order_uuid', $order->uuid)
                            ->where('driver_uuid', $order->driver_assigned_uuid)->whereNotNull('arrived_at')->exists();
                        if ($order->status === 'enroute' && $arrival) {
                            $service->reply($row, 'Tu repartidor ya está cerca.', 'arrival:'.$row->uuid.':'.$order->uuid);
                        }
                        if ($order->status === 'completed' && $row->step !== 'rating') $service->save($row, ['step' => 'rating']);
                        if (in_array($order->status, ['canceled', 'failed'], true)) $service->save($row, ['step' => 'finished']);
                        return;
                    }
                    $minutes = filter_var(config('mandaditos_whatsapp.reminder_minutes'), FILTER_VALIDATE_INT);
                    if (!$minutes || $minutes < 1 || !$row->last_inbound_at || in_array($row->step, ['quote', 'finished'], true)) return;
                    if (Carbon::parse($row->last_inbound_at)->diffInMinutes(now(), false) < $minutes) return;
                    if (!$row->reminded_at) {
                        $service->reply($row, 'Seguimos atentos a tu respuesta. Escribe AYUDA si necesitas atención de una persona.');
                        $service->save($row, ['reminded_at' => now()]);
                    } elseif (Carbon::parse($row->reminded_at)->diffInMinutes(now(), false) >= $minutes) {
                        $service->save($row, ['paused' => true, 'label' => 'Problema']);
                        $service->reply($row, 'Administración continuará tu solicitud para ayudarte.');
                    }
                });
            }
        });
        $this->info('Salida procesada: '.$transport->flush());
        return self::SUCCESS;
    }
}
