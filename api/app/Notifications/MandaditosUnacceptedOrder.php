<?php

namespace App\Notifications;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Notifications\Notification;

class MandaditosUnacceptedOrder extends Notification
{
    public function __construct(private Order $order) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return ['event' => 'mandaditos.order_unaccepted', 'title' => 'Pedido sin aceptar',
            'body' => 'El pedido '.$this->order->public_id.' lleva al menos cinco minutos sin aceptación.',
            'data' => ['id' => $this->order->public_id, 'type' => 'order', 'mandaditos_order_uuid' => $this->order->uuid]];
    }
}
