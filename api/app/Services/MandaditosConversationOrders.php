<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Customer;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Waypoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MandaditosConversationOrders
{
    public function create(object $conversation, array $input): Order
    {
        return app(MandaditosLogistics::class)->atomic($conversation->company_uuid, function () use ($conversation, $input) {
            $conversation = DB::table('mandaditos_conversations')->where('uuid', $conversation->uuid)->first();
            if ($conversation->order_uuid) {
                return Order::withoutGlobalScopes()->where('company_uuid', $conversation->company_uuid)->whereKey($conversation->order_uuid)->firstOrFail();
            }
            $data = Validator::make($input, [
                'stores' => 'required|array|min:1|max:10', 'stores.*' => 'required|string|distinct|max:64',
                'destination' => 'required|string|max:64', 'customer' => 'nullable|string|max:64',
                'products' => 'required|array|min:1|max:100', 'products.*.name' => 'required|string|max:180',
                'products.*.quantity' => 'required|integer|min:1|max:1000',
            ])->validate();
            $company = $conversation->company_uuid;
            $draft = json_decode($conversation->draft, true, flags: JSON_THROW_ON_ERROR);
            abort_unless(isset($draft['name'], $draft['address'], $draft['cash_cents']), 422, 'Completa los datos y el efectivo del cliente.');
            $places = Place::withoutGlobalScopes()->where('company_uuid', $company)->whereNull('deleted_at')
                ->whereIn('public_id', array_merge($data['stores'], [$data['destination']]))->get()->keyBy('public_id');
            abort_unless($places->count() === count($data['stores']) + 1, 422, 'Selecciona tiendas y un destino distintos dentro de la organización.');
            $destination = $places[$data['destination']];
            $config = OrderConfig::withoutGlobalScopes()->where('company_uuid', $company)->where('key', 'mandaditos')->firstOrFail();
            $customer = isset($data['customer']) ? Customer::withoutGlobalScopes()->where('company_uuid', $company)
                ->whereNull('deleted_at')->where('public_id', $data['customer'])->firstOrFail() : null;
            if (!$customer) {
                $customer = Customer::create(['company_uuid' => $company, 'name' => $draft['name'],
                    'phone' => '+'.$conversation->phone, 'place_uuid' => $destination->uuid, 'type' => 'customer']);
            }
            $payload = Payload::create(['company_uuid' => $company, 'pickup_uuid' => $places[$data['stores'][0]]->uuid, 'dropoff_uuid' => $destination->uuid]);
            foreach (array_merge($data['stores'], [$data['destination']]) as $index => $id) {
                Waypoint::create(['company_uuid' => $company, 'payload_uuid' => $payload->uuid,
                    'place_uuid' => $places[$id]->uuid, 'order' => $index,
                    'type' => $id === $data['destination'] ? 'dropoff' : 'pickup']);
            }
            foreach ($data['products'] as $product) {
                Entity::create(['company_uuid' => $company, 'payload_uuid' => $payload->uuid,
                    'name' => $product['name'], 'description' => 'Cantidad solicitada: '.$product['quantity'],
                    'destination_uuid' => $destination->uuid]);
            }
            $order = Order::create(['company_uuid' => $company, 'order_config_uuid' => $config->uuid,
                'payload_uuid' => $payload->uuid, 'customer_uuid' => $customer->uuid, 'customer_type' => Customer::class,
                'internal_id' => $conversation->folio, 'type' => 'mandaditos', 'status' => 'created',
                'adhoc' => true, 'adhoc_strategy' => 'broadcast', 'started' => false, 'dispatched' => false,
                'notes' => $draft['address'], 'meta' => ['mandaditos_conversation_uuid' => $conversation->uuid,
                    'customer_cash_available_cents' => $draft['cash_cents'], 'requested_products' => $data['products']]]);
            app(MandaditosConversations::class)->save($conversation, ['order_uuid' => $order->uuid, 'step' => 'quote', 'quote_id' => null]);
            return $order;
        });
    }
}
