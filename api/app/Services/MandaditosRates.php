<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Str;

class MandaditosRates
{
    public function __construct(private MandaditosRateCalculator $calculator) {}

    private function events(Order $order)
    {
        return $order->getConnection()->table('mandaditos_rate_events')
            ->where('company_uuid', $order->company_uuid)->where('order_uuid', $order->uuid);
    }

    public function history(Order $order): array
    {
        return $this->events($order)->orderByDesc('id')->get()->map(fn ($row) => $this->present($row))->all();
    }

    private function present(object $row): array
    {
        unset($row->fingerprint, $row->request_key, $row->company_uuid, $row->order_uuid);
        $row->snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        return (array) $row;
    }

    private function orderSnapshot(Order $order): array
    {
        $payload = $order->payload()->first();
        abort_unless($payload, 422, 'Completa las tiendas y el destino del pedido.');
        $destination = $payload->getDropoffOrLastWaypoint();
        $places = collect([$payload->getPickupOrFirstWaypoint()])->concat($payload->waypoints()->get())
            ->filter()->unique('uuid')->reject(fn ($place) => $place->uuid === $destination?->uuid)->values();
        abort_unless($destination && $places->isNotEmpty(), 422, 'Completa las tiendas y el destino del pedido.');
        $stops = $places->push($destination)->map(fn ($place) => [
            'uuid' => $place->uuid, 'city' => Str::lower(Str::ascii(trim((string) $place->city))),
            'country' => Str::upper(trim((string) $place->country)),
            'address' => (string) $place->street1,
            'location' => $place->location?->toWkt(),
        ])->all();
        $products = $payload->entities()->orderBy('uuid')->get()->map(fn ($entity) => [
            'uuid' => $entity->uuid, 'name' => $entity->name, 'description' => $entity->description,
            'destination_uuid' => $entity->destination_uuid,
        ])->all();
        return ['customer_uuid' => $order->customer_uuid, 'stops' => $stops, 'products' => $products];
    }

    public function requireConfirmation(Order $order, bool $allowPreviouslyDispatched = false): void
    {
        $last = $this->events($order)->orderByDesc('id')->first();
        if (!$last && $allowPreviouslyDispatched && $order->getOriginal('mandaditos_rate_ready') &&
            ($order->getOriginal('dispatched') || $order->getOriginal('started'))) {
            return;
        }
        if (!$last || $last->action !== 'confirmed') {
            abort(409, 'Confirma la cotización vigente antes de continuar.');
        }
        $snapshot = json_decode($last->snapshot, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(array_intersect_key($snapshot, array_flip(['customer_uuid', 'stops', 'products'])) == $this->orderSnapshot($order),
            409, 'El cliente, el itinerario o los productos cambiaron después de confirmar la tarifa.');
    }

    public function change(Order $order, string $actor, array $input, ?string $driver = null): array
    {
        $callback = function () use ($order, $actor, $input, $driver) {
            $order = $order->newQuery()->whereKey($order->uuid)->where('company_uuid', $order->company_uuid)->lockForUpdate()->firstOrFail();
            abort_if($driver && $driver !== $order->driver_assigned_uuid, 404);
            $action = $input['action'];
            $key = $input['request_key'];
            unset($input['request_key']);
            if (isset($input['facts'])) {
                ksort($input['facts']);
            }
            $hash = hash('sha256', json_encode([$actor, $input], JSON_THROW_ON_ERROR));
            $prior = $this->events($order)->where('request_key', $key)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->fingerprint, $hash), 409, 'La clave ya se utilizó para otra operación.');
                return $this->present($prior);
            }
            $last = $this->events($order)->orderByDesc('id')->first();
            $previous = $last ? $this->present($last) : null;
            $orderSnapshot = $this->orderSnapshot($order);
            $stops = $orderSnapshot['stops'];
            abort_if(in_array($order->status, ['canceled', 'cancelled', 'failed', 'completed', 'purchased', 'enroute'], true)
                && $action !== 'correction', 409, 'El pedido ya no admite cambios de tarifa previos a la compra.');
            $snapshot = $previous['snapshot'] ?? [];
            if ($action === 'confirmed') {
                abort_unless($previous && (int) $previous['id'] === (int) $input['expected_id'] && $previous['action'] !== 'confirmed', 409, 'La cotización cambió.');
                abort_unless(array_intersect_key($snapshot, $orderSnapshot) == $orderSnapshot,
                    409, 'Vuelve a cotizar el pedido vigente.');
                $amount = $previous['amount_cents'];
                $snapshot['confirmed_event_id'] = $previous['id'];
                $snapshot['confirmation_reference'] = $input['reference'];
                if (!$order->dispatched && !$order->started) {
                    $financePolicy = app(MandaditosFinance::class)->policy($order->company_uuid);
                    $snapshot['earnings_basis_points'] = $financePolicy['earnings_basis_points'] ?? null;
                    $snapshot['finance_policy_version'] = $financePolicy['version'] ?? null;
                }
            } elseif ($action === 'correction') {
                abort_unless($previous && (int) $previous['id'] === (int) $input['expected_id'], 409, 'La cotización cambió.');
                $amount = (int) $input['amount_cents'];
                abort_if($snapshot['calculation']['kind'] === 'registered_business' && $amount !== 2500, 422, 'El negocio registrado conserva la tarifa fija.');
                unset($snapshot['confirmed_event_id'], $snapshot['confirmation_reference']);
                $snapshot['reason'] = $input['reason'];
                $snapshot['previous_amount_cents'] = $previous['amount_cents'];
            } else {
                abort_if($action === 'quote' && ($order->dispatched || $order->started), 409, 'Usa un ajuste para un pedido despachado.');
                abort_if($action === 'adjustment' && (!$previous || !in_array($order->status, ['started', 'at_store', 'shopping'], true)),
                    409, 'Solo se ajusta un pedido activo antes de completar la compra.');
                $db = $order->getConnection();
                $ruleQuery = $db->table('mandaditos_rate_rules')->where('company_uuid', $order->company_uuid);
                $version = $action === 'adjustment' ? ($snapshot['rule_version'] ?? null) : null;
                $rule = $action === 'adjustment' ? $ruleQuery->where('version', $version)->first() : $ruleQuery->orderByDesc('version')->first();
                $registered = $order->customer_uuid && $db->table('mandaditos_registered_businesses')
                    ->where('company_uuid', $order->company_uuid)->where('contact_uuid', $order->customer_uuid)->exists();
                abort_if($registered && collect($stops)->contains(fn ($stop) => $stop['city'] === '' || $stop['country'] === ''),
                    422, 'Completa la ciudad y el país de todas las paradas del negocio registrado.');
                $local = collect($stops)->every(fn ($stop) => $stop['country'] === 'MX' &&
                    in_array($stop['city'], ['huejuquilla', 'huejuquilla el alto'], true));
                $facts = array_replace($input['facts'] ?? [], ['stores' => count($stops) - 1]);
                $rules = $rule ? json_decode($rule->rules, true, flags: JSON_THROW_ON_ERROR) : null;
                $calculation = $this->calculator->calculate($facts, $rules, $registered && $local);
                $amount = $calculation['amount_cents'];
                $snapshot = [
                    'rule_version' => $rule?->version, 'fixed_policy_version' => $calculation['kind'] === 'registered_business' ? 1 : null,
                    'registered_business' => (bool) $registered, 'local' => $local, 'calculation' => $calculation,
                    'reason' => $input['reason'] ?? null, 'previous_amount_cents' => $previous['amount_cents'] ?? null,
                    'earnings_basis_points' => $snapshot['earnings_basis_points'] ?? null,
                    'finance_policy_version' => $snapshot['finance_policy_version'] ?? null,
                ] + $orderSnapshot;
            }
            $id = $order->getConnection()->table('mandaditos_rate_events')->insertGetId([
                'company_uuid' => $order->company_uuid, 'order_uuid' => $order->uuid, 'actor_uuid' => $actor,
                'request_key' => $key, 'fingerprint' => $hash, 'action' => $action, 'amount_cents' => $amount,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            $flags = ['mandaditos_rate_pending' => $action !== 'confirmed' && !in_array($order->status, ['purchased', 'enroute', 'completed', 'canceled', 'cancelled', 'failed'], true)];
            if ($action === 'confirmed') {
                $flags['mandaditos_rate_ready'] = true;
            } elseif (!$order->dispatched && !$order->started) {
                $flags['mandaditos_rate_ready'] = false;
            }
            $order->getConnection()->table('orders')->where('company_uuid', $order->company_uuid)->where('uuid', $order->uuid)->update($flags);
            return $this->present($this->events($order)->where('id', $id)->first());
        };
        return app(MandaditosLogistics::class)->atomic($order->company_uuid, $callback, $order->getConnectionName());
    }
}
