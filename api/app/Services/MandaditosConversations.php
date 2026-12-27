<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MandaditosConversations
{
    public function receive(string $company, string $phone, string $providerId, string $body, array $payload = []): void
    {
        app(MandaditosLogistics::class)->atomic($company, function () use ($company, $phone, $providerId, $body, $payload) {
            $adminCommand = app(MandaditosAdminCommands::class)->matches($body);
            if (DB::table('mandaditos_chat_messages')->where('provider_id', $providerId)->exists()) return;
            $conversation = DB::table('mandaditos_conversations')->where('company_uuid', $company)->where('phone', $phone)->first();
            if (!$conversation) {
                $uuid = (string) Str::uuid();
                $driverContact = \Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes()->where('company_uuid', $company)
                    ->whereNull('deleted_at')->whereHas('user', fn ($users) => $users->whereIn('phone', [$phone, '+'.$phone]))->exists();
                DB::table('mandaditos_conversations')->insert([
                    'uuid' => $uuid, 'company_uuid' => $company, 'phone' => $phone,
                    'folio' => 'WA-'.strtoupper(substr(str_replace('-', '', $uuid), 0, 12)),
                    'step' => 'products', 'draft' => '{}', 'paused' => $driverContact, 'label' => $driverContact ? 'Repartidor' : 'Pedido activo',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $conversation = DB::table('mandaditos_conversations')->where('uuid', $uuid)->first();
            }
            DB::table('mandaditos_chat_messages')->insert([
                'conversation_uuid' => $conversation->uuid, 'provider_id' => $providerId,
                'direction' => 'in', 'body' => $adminCommand ? '[Comando administrativo con PIN oculto]' : $body, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'received', 'created_at' => now(),
            ]);
            $this->save($conversation, ['last_inbound_at' => now(), 'reminded_at' => null]);
            if ($adminCommand) {
                $this->reply($conversation, app(MandaditosAdminCommands::class)->answer($company, $phone, $body), human: true);
                return;
            }
            if ($conversation->paused) return;
            $draft = json_decode($conversation->draft, true, flags: JSON_THROW_ON_ERROR);
            $text = mb_strtolower(trim($body));
            if ($conversation->step === 'substitution') {
                if (!in_array($text, ['sí', 'si', 'no'], true)) {
                    $this->reply($conversation, 'Responde SÍ para aprobar la sustitución o NO para rechazarla.');
                    return;
                }
                $decision = $draft['substitution'] ?? null;
                if (!$decision) return;
                $decision['approved'] = $text !== 'no';
                $decision['decided_at'] = now()->toIso8601String();
                $decision['message_id'] = $providerId;
                $order = Order::withoutGlobalScopes()->where('company_uuid', $company)->whereKey($decision['order_uuid'])->firstOrFail();
                abort_unless(in_array($order->status, ['at_store', 'shopping'], true), 409, 'El pedido ya no admite sustituciones.');
                $meta = (array) $order->meta;
                $meta['mandaditos_substitutions'][$decision['id']] = $decision;
                $order->meta = $meta;
                $order->save();
                unset($draft['substitution']);
                $this->save($conversation, ['draft' => json_encode($draft), 'step' => 'active']);
                $this->reply($conversation, $decision['approved'] ? 'Sustitución aprobada y registrada en el pedido.' : 'Sustitución rechazada y registrada en el pedido.');
                return;
            }
            if ($conversation->step === 'transcript') {
                if (in_array($text, ['sí', 'si'], true)) {
                    $draft['products'] = $draft['transcript'];
                    unset($draft['transcript']);
                    $this->save($conversation, ['draft' => json_encode($draft), 'step' => 'stores']);
                    $this->reply($conversation, '¿En qué tienda o tiendas debemos comprar?');
                } else {
                    $this->save($conversation, ['paused' => true, 'label' => 'Problema']);
                    $this->reply($conversation, 'Indica la corrección de la transcripción para que la revise administración.');
                }
                return;
            }
            if (in_array($text, ['ayuda', 'admin', 'problema', 'hablar con una persona'], true)) {
                $this->save($conversation, ['paused' => true, 'label' => 'Problema']);
                $this->reply($conversation, 'Pedí apoyo a administración. Una persona continuará esta conversación.');
                return;
            }
            if (($payload['type'] ?? 'text') === 'audio') {
                $automatic = config('mandaditos_whatsapp.transcription_key') && config('mandaditos_whatsapp.transcription_model');
                $this->save($conversation, ['paused' => !$automatic, 'step' => 'audio', 'label' => $automatic ? 'Pedido activo' : 'Problema']);
                $this->reply($conversation, 'Recibimos tu nota de voz. Administración revisará su transcripción contigo antes de continuar.');
                return;
            }
            if (!in_array($payload['type'] ?? 'text', ['text', 'location', 'reaction'], true)) {
                $this->save($conversation, ['paused' => true, 'label' => 'Problema']);
                $this->reply($conversation, 'Recibimos el archivo. Administración revisará tu mensaje contigo.');
                return;
            }
            if (($payload['type'] ?? 'text') === 'location' && $conversation->step !== 'address') {
                $this->reply($conversation, 'Comparte esa ubicación cuando te pidamos el domicilio de entrega. Continúa con el dato que estamos solicitando.');
                return;
            }
            if ($conversation->step === 'rating' && in_array($text, ['👍', '👎'], true)) {
                if ($conversation->order_uuid) {
                    DB::table('mandaditos_order_ratings')->insertOrIgnore(['order_uuid' => $conversation->order_uuid,
                        'company_uuid' => $company, 'folio' => $conversation->folio, 'rating' => $text, 'rated_at' => now()]);
                }
                $this->save($conversation, ['rating' => $text, 'step' => 'finished']);
                $this->reply($conversation, 'Gracias por calificarnos.');
                return;
            }
            if ($conversation->step === 'confirmation') {
                if (in_array($text, ['sí', 'si'], true)) {
                    $this->confirm($conversation, $providerId);
                } else {
                    $this->save($conversation, ['paused' => true, 'label' => 'Problema']);
                    $this->reply($conversation, 'Dinos qué debemos corregir. Administración actualizará el pedido y te pediremos una nueva confirmación.');
                }
                return;
            }
            if ($conversation->step === 'review') {
                if (in_array($text, ['sí', 'si'], true)) {
                    $this->save($conversation, ['step' => 'quote']);
                    $this->reply($conversation, 'Gracias. Prepararemos la cotización y te pediremos confirmar la tarifa antes de despachar.');
                } else {
                    $this->save($conversation, ['paused' => true, 'label' => 'Problema']);
                    $this->reply($conversation, 'Indica la corrección para que administración actualice tu solicitud.');
                }
                return;
            }
            if (in_array($conversation->step, ['quote', 'active'], true)) {
                $this->reply($conversation, 'Tu pedido está en atención. Escribe AYUDA si necesitas hablar con administración.');
                return;
            }
            if (in_array($conversation->step, ['finished', 'rating'], true)) {
                $draft = array_intersect_key($draft, ['previous' => true]);
                $conversation->step = 'products';
                $conversation->folio = 'WA-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12));
                $this->save($conversation, ['folio' => $conversation->folio, 'step' => 'products', 'order_uuid' => null, 'quote_id' => null, 'rating' => null]);
            }
            if ($conversation->step === 'products' && preg_match('/lo mismo|último pedido|ultima vez|vez pasada/u', $text)) {
                $previous = $draft['previous'] ?? null;
                if ($previous) {
                    $draft = $previous + ['previous' => $previous];
                    $this->save($conversation, ['draft' => json_encode($draft), 'step' => 'review']);
                    $this->reply($conversation, $this->summary($draft)."\n¿Confirmas estos datos? Responde SÍ o indica la corrección.");
                } else {
                    $this->reply($conversation, 'Todavía no tenemos un pedido anterior confirmado. ¿Qué productos y cantidades necesitas?');
                }
                return;
            }
            if ($conversation->step === 'products' && in_array($text, ['hola', 'buenas', 'nuevo pedido'], true)) {
                $this->reply($conversation, '¿Qué productos y cantidades quieres que compremos?');
                return;
            }
            $steps = [
                'products' => ['stores', '¿En qué tienda o tiendas debemos comprar?'],
                'stores' => ['address', 'Comparte tu ubicación de WhatsApp o escribe dirección y referencias de entrega.'],
                'address' => ['name', '¿Cuál es tu nombre? Tu teléfono es el de esta conversación.'],
                'name' => ['cash', '¿Con cuánto efectivo pagarás para preparar tu cambio? Escribe el importe en pesos.'],
                'cash' => ['review', ''],
            ];
            if (!isset($steps[$conversation->step])) return;
            if ($conversation->step === 'cash') {
                if (!preg_match('/^\$?\s*(\d{1,6})(?:[.,](\d{1,2}))?\s*$/', $body, $match)) {
                    $this->reply($conversation, 'Escribe solo el importe, por ejemplo 200 o 200.50.');
                    return;
                }
                $draft['cash_cents'] = (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
            } else {
                $draft[$conversation->step] = trim($body);
                if ($conversation->step === 'address' && isset($payload['location'])) $draft['location'] = $payload['location'];
            }
            [$step, $question] = $steps[$conversation->step];
            $this->save($conversation, ['draft' => json_encode($draft, JSON_THROW_ON_ERROR), 'step' => $step]);
            $this->reply($conversation, $step === 'review'
                ? $this->summary($draft)."\n¿Están correctos estos datos? Responde SÍ o indica la corrección."
                : $question);
        });
    }

    public function summary(array $draft): string
    {
        $cash = (int) ($draft['cash_cents'] ?? 0);
        return "Productos: ".($draft['products'] ?? '')."\nTiendas: ".($draft['stores'] ?? '')
            ."\nEntrega: ".($draft['address'] ?? '')."\nNombre: ".($draft['name'] ?? '')
            ."\nPagará con: $".intdiv($cash, 100).'.'.str_pad((string) ($cash % 100), 2, '0', STR_PAD_LEFT);
    }

    public function reply(object $conversation, string $body, ?string $dedupe = null, bool $human = false): void
    {
        foreach (mb_str_split($body, 3500) as $index => $part) {
            DB::table('mandaditos_chat_messages')->insertOrIgnore([
                'conversation_uuid' => $conversation->uuid, 'direction' => 'out',
                'body' => '['.$conversation->folio.'] '.$part, 'payload' => json_encode([
                    'human' => $human || (bool) DB::table('mandaditos_conversations')->where('uuid', $conversation->uuid)->value('paused'),
                ]),
                'status' => 'pending', 'dedupe_key' => $dedupe === null ? null : $dedupe.':'.$index,
                'created_at' => now(),
            ]);
        }
    }

    public function save(object $conversation, array $changes): void
    {
        DB::table('mandaditos_conversations')->where('uuid', $conversation->uuid)
            ->update($changes + ['updated_at' => now()]);
    }

    public function offerQuote(object $conversation, Order $order): void
    {
        abort_unless($conversation->company_uuid === $order->company_uuid && $order->type === 'mandaditos' &&
            !in_array($order->status, MandaditosLogistics::TERMINAL, true), 422, 'Pedido incompatible con esta conversación.');
        $event = DB::table('mandaditos_rate_events')->where('order_uuid', $order->uuid)->orderByDesc('id')->first();
        abort_unless($event && $event->action !== 'confirmed', 409, 'Genera una cotización nueva desde la tarifa del pedido.');
        $draft = json_decode($conversation->draft, true, flags: JSON_THROW_ON_ERROR);
        $payload = $order->payload;
        $destination = $payload?->getDropoffOrLastWaypoint();
        $stops = collect([$payload?->getPickupOrFirstWaypoint()])->concat($payload?->waypoints ?? [])
            ->filter()->unique('uuid')->reject(fn ($place) => $place->uuid === $destination?->uuid);
        $draft['stores'] = $stops->map(fn ($place) => trim($place->name.' '.$place->street1))->implode(' → ');
        $draft['address'] = trim(($destination?->name ?? '').' '.($destination?->street1 ?? ''));
        $draft['products'] = $payload?->entities()->get()->map(fn ($entity) => $entity->name.' '.$entity->description)->implode("\n") ?? '';
        $draft['name'] = $order->customer?->name ?? $draft['name'] ?? '';
        $amount = (int) $event->amount_cents;
        $this->save($conversation, ['order_uuid' => $order->uuid, 'quote_id' => $event->id, 'step' => 'confirmation', 'paused' => false, 'draft' => json_encode($draft)]);
        $this->reply($conversation, $this->summary($draft)."\nPedido: ".$order->public_id
            ."\nTarifa del backend: $".intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT)
            ."\nResponde SÍ para confirmar este pedido y esta tarifa.", 'quote:'.$conversation->uuid.':'.$event->id);
    }

    private function confirm(object $conversation, string $messageId): void
    {
        $order = Order::withoutGlobalScopes()->where('company_uuid', $conversation->company_uuid)->whereKey($conversation->order_uuid)->firstOrFail();
        $latest = DB::table('mandaditos_rate_events')->where('order_uuid', $order->uuid)->orderByDesc('id')->first();
        if (!$latest || (int) $latest->id !== (int) $conversation->quote_id) {
            $this->save($conversation, ['paused' => true, 'label' => 'Problema']);
            $this->reply($conversation, 'La cotización cambió. Administración enviará el resumen actualizado para que lo confirmes.');
            return;
        }
        app(MandaditosRates::class)->change($order, $conversation->uuid, [
            'action' => 'confirmed', 'expected_id' => (int) $latest->id,
            'reference' => 'WhatsApp '.$messageId, 'request_key' => 'wa_'.substr(hash('sha256', $messageId), 0, 50),
        ]);
        $draft = json_decode($conversation->draft, true, flags: JSON_THROW_ON_ERROR);
        $draft['previous'] = array_intersect_key($draft, array_flip(['products', 'stores', 'address', 'name', 'cash_cents', 'location']));
        $this->save($conversation, ['draft' => json_encode($draft), 'step' => 'active', 'label' => 'Pedido activo']);
        $order->refresh();
        $queued = DB::table('mandaditos_next_orders')->where('company_uuid', $order->company_uuid)->where('order_uuid', $order->uuid)->exists();
        if (!$order->dispatched && !$order->started && !$queued) {
            app(MandaditosRates::class)->requireConfirmation($order);
            if (!$order->driver_assigned_uuid) {
                $order->adhoc = true;
                $order->save();
            }
            $order->dispatchWithActivity();
        }
        $this->reply($conversation, $queued ? 'Pedido y tarifa confirmados. Tu pedido espera al repartidor reservado.'
            : 'Pedido y tarifa confirmados. Avisaremos cuando el repartidor lo acepte.');
        if (!$queued && !$order->driver_assigned_uuid) {
            $drivers = \Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes();
            app(MandaditosLogistics::class)->filterEligible($drivers, $order->company_uuid);
            if (!$drivers->exists()) $this->reply($conversation, 'Ahorita no hay repartidor disponible. Te avisamos en cuanto uno acepte tu pedido.');
        }
    }
}
