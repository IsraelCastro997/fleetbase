<?php

namespace App\Services;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\Models\Company;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Event;

/** The MySQL company row is the serialization boundary for the small local MVP.
 * Lock order: company, drivers by uuid, then orders by uuid. No Redis lock.
 */
class MandaditosLogistics
{
    public const TERMINAL = ['completed', 'canceled', 'cancelled', 'failed'];
    private array $contexts = [];
    private array $rollbackActions = [];
    private array $effects = [];
    private array $refusals = [];

    public function atomic(string $company, callable $callback, ?string $connection = null): mixed
    {
        $db = (new Order())->setConnection($connection)->getConnection();
        $key = $db->getName() . ':' . $company;
        if (isset($this->contexts[$key])) {
            return $callback();
        }
        if ($db->transactionLevel() !== 0) {
            $this->conflict('The logistics service must own the outer transaction.');
        }

        // Defer domain events, not Eloquent lifecycle validation. Laravel discards
        // this buffer on exception; queue connections also honor after_commit.
        $events = array_map(fn ($path) => 'Fleetbase\\FleetOps\\Events\\' . basename($path, '.php'),
            glob(dirname((new \ReflectionClass(Order::class))->getFileName(), 2) . '/Events/*.php'));
        $events = array_merge($events, array_map(fn ($path) => 'Fleetbase\\Events\\' . basename($path, '.php'),
            glob(dirname((new \ReflectionClass(\Fleetbase\Events\ResourceLifecycleEvent::class))->getFileName()) . '/*.php')));

        $queueConfig = config('queue.connections');
        foreach ($queueConfig as $name => $settings) {
            config(["queue.connections.{$name}.after_commit" => true]);
        }
        $committed = false;
        try {
        return Event::defer(function () use ($db, $company, $callback, $key, &$committed) {
            return $db->transaction(function () use ($db, $company, $callback, $key, &$committed) {
                Company::on($db->getName())->withoutGlobalScopes()->whereKey($company)->lockForUpdate()->firstOrFail();
                $db->afterCommit(function () use (&$committed) { $committed = true; });
                $this->contexts[$key] = true;
                try {
                    $result = $callback();
                    // Core CRUD can catch a domain exception and replace its 409
                    // with a generic response. Preserve the original refusal and
                    // guarantee rollback even if that handler swallowed it.
                    if (isset($this->refusals[$key])) {
                        throw new HttpResponseException($this->refusals[$key]);
                    }
                    if ($result instanceof \Symfony\Component\HttpFoundation\Response && $result->getStatusCode() >= 400) {
                        throw new HttpResponseException($result);
                    }
                    $this->reconcile($company, $db->getName());
                    return $result;
                } finally {
                    unset($this->contexts[$key]);
                }
            });
        }, $events);
        } catch (\Throwable $e) {
            if (!$committed) {
                foreach ($this->rollbackActions[$key] ?? [] as $compensate) { $compensate(); }
            }
            throw $e;
        } finally {
            unset($this->rollbackActions[$key]);
            unset($this->effects[$key]);
            unset($this->refusals[$key]);
            config(['queue.connections' => $queueConfig]);
        }
    }

    public function onRollback(Order $order, callable $action): void
    {
        $key = $order->getConnection()->getName() . ':' . $order->company_uuid;
        if (!isset($this->contexts[$key])) { $this->conflict('Evidence requires a logistics transaction.'); }
        $this->rollbackActions[$key][] = $action;
    }

    public function afterCommitOnce(Order $order, string $id, callable $action): void
    {
        $key = $order->getConnection()->getName() . ':' . $order->company_uuid;
        if (isset($this->effects[$key][$id])) { return; }
        $this->effects[$key][$id] = true;
        $order->getConnection()->afterCommit($action);
    }

    public function active($query)
    {
        return $query->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::TERMINAL))
            ->where(fn ($q) => $q->where('started', true)->orWhereNull('scheduled_at')->orWhere('dispatched', true));
    }

    public function eligible(Driver $driver, ?string $exceptOrder = null): bool
    {
        return $this->driverEligibilityError($driver, $exceptOrder) === null;
    }

    private function driverEligibilityError(Driver $driver, ?string $exceptOrder): ?string
    {
        if (!$driver->mandaditos_approved_at || $driver->user?->status !== 'active') {
            return 'Repartidor: la cuenta debe estar aprobada y habilitada para recibir pedidos.';
        }
        if ($driver->mandaditos_finance_blocked) {
            return 'Repartidor: la cuenta tiene un bloqueo por cobranza.';
        }
        $activeOrder = $this->active(Order::on($driver->getConnectionName())->withoutGlobalScopes()
            ->where('company_uuid', $driver->company_uuid)->where('type', 'mandaditos')
            ->where('driver_assigned_uuid', $driver->uuid)
            ->when($exceptOrder, fn ($q) => $q->where('uuid', '!=', $exceptOrder)))
            ->first(['public_id']);
        if ($activeOrder) {
            return "Repartidor: tiene el pedido {$activeOrder->public_id} abierto. Al entregarlo, cancelarlo o liberar su asignación, podrá recibir otro.";
        }
        if (!$driver->online || $driver->status !== 'available') {
            return 'Repartidor: debe estar conectado y disponible en Navigator para recibir pedidos.';
        }
        if ($driver->getConnection()->table('mandaditos_next_orders')->where('company_uuid', $driver->company_uuid)
            ->where('driver_uuid', $driver->uuid)->when($exceptOrder, fn ($q) => $q->where('order_uuid', '!=', $exceptOrder))->exists()) {
            return 'Repartidor: ya tiene reservado su siguiente pedido.';
        }
        return null;
    }

    public function filterEligible($query, string $company): void
    {
        $table = $query->getModel()->getTable();
        $query->where("{$table}.company_uuid", $company)->where("{$table}.online", true)
            ->where("{$table}.status", 'available')->whereNotNull("{$table}.mandaditos_approved_at")
            ->where("{$table}.mandaditos_finance_blocked", false)
            ->whereHas('user', fn ($users) => $users->where('status', 'active'))
            ->whereNotExists(fn ($next) => $next->selectRaw('1')->from('mandaditos_next_orders')
                ->where('company_uuid', $company)->whereColumn('driver_uuid', "{$table}.uuid"))
            ->whereNotExists(function ($orders) use ($table, $company) {
                $orders->selectRaw('1')->from('orders')->where('orders.company_uuid', $company)
                    ->where('orders.type', 'mandaditos')->whereColumn('orders.driver_assigned_uuid', "{$table}.uuid")
                    ->whereNull('orders.deleted_at')->where(fn ($q) => $q->whereNull('orders.status')->orWhereNotIn('orders.status', self::TERMINAL))
                    ->where(fn ($q) => $q->where('orders.started', true)->orWhereNull('orders.scheduled_at')->orWhere('orders.dispatched', true));
            });
    }

    public function guard(Order $order): void
    {
        if ($order->exists && $order->getOriginal('type') === 'mandaditos' && $order->type !== 'mandaditos') {
            $this->conflict('An existing Mandaditos order cannot change type.');
        }
        if ($order->type !== 'mandaditos' || !$order->isDirty([
            'driver_assigned_uuid', 'status', 'started', 'dispatched', 'scheduled_at', 'deleted_at', 'type',
        ])) {
            return;
        }
        if ($order->isDirty('scheduled_at') && $order->scheduled_at !== null) {
            $this->conflict('Fecha y hora programadas (scheduled_at): los pedidos Mandaditos se guardan sin programación. Elimina ese valor y vuelve a guardar.');
        }

        if ($order->exists && $order->isDirty(['driver_assigned_uuid', 'dispatched', 'started']) &&
            ($order->driver_assigned_uuid || $order->dispatched || $order->started) &&
            $this->nextOrderReservation($order)->exists()) {
            $this->conflict('Este pedido está en cola. Espera a que se asigne al quedar disponible el repartidor o quita la reserva desde Console.');
        }

        if (($order->isDirty('dispatched') && $order->dispatched) || ($order->isDirty('started') && $order->started)) {
            abort_unless($order->exists, 409, 'Guarda primero el pedido como borrador y confirma su tarifa.');
            app(MandaditosRates::class)->requireConfirmation($order, $order->getOriginal('dispatched') && !$order->isDirty('dispatched'));
        }

        $key = $order->getConnection()->getName() . ':' . $order->company_uuid;
        if (!isset($this->contexts[$key])) {
            $this->conflict('Mandaditos mutations must use the logistics transaction.');
        }
        $allowed = array_merge($order->config()->activities()->pluck('code')->all(), self::TERMINAL);
        if (!in_array($order->status, $allowed, true)) {
            $this->conflict('Invalid Mandaditos order status.');
        }
        if ($order->exists && $order->isDirty('status')) {
            $this->transition($order, (string) $order->getOriginal('status'), (string) $order->status);
        }
        if ($order->driver_assigned_uuid && !in_array($order->status, self::TERMINAL, true) &&
            ($order->isDirty('driver_assigned_uuid') || $order->isDirty('started'))) {
            $driver = Driver::on($order->getConnectionName())->withoutGlobalScopes()
                ->where('company_uuid', $order->company_uuid)->whereNull('deleted_at')
                ->whereKey($order->driver_assigned_uuid)->lockForUpdate()->first();
            $error = $driver
                ? $this->driverEligibilityError($driver, $order->uuid)
                : 'Repartidor: no se encontró en esta organización.';
            if ($error !== null) {
                $this->conflict($error);
            }
        }
    }

    public function transition(Order $order, string $from, string $to): void
    {
        if ($from === $to) { return; }
        if (in_array($to, ['dispatched', 'started', 'shopping', 'purchased'], true)) {
            app(MandaditosRates::class)->requireConfirmation($order, $to !== 'dispatched');
        }
        if (in_array($from, self::TERMINAL, true)) { $this->conflict('Finished orders cannot advance.'); }
        $current = $order->config()->activities()->firstWhere('code', $from);
        $next = $current ? (array) $current->get('activities', []) : [];
        if (!in_array($to, $next, true) && !in_array($to, ['canceled', 'failed'], true)) {
            $this->conflict('This activity is not the next permitted step.');
        }
        if (in_array($to, ['purchased', 'completed'], true)) {
            $this->proofFor($order, $to);
        }
    }

    public function proofFor(Order $order, string $activity, ?string $reference = null): Proof
    {
        $proof = Proof::where('company_uuid', $order->company_uuid)->where('order_uuid', $order->uuid)
            ->whereNotNull('file_uuid')->where('data->activity_code', $activity)
            ->where('data->driver_uuid', $order->driver_assigned_uuid)
            ->whereHas('file', fn ($files) => $files->where('disk', 'mandaditos_evidence'))
            ->when($reference !== null, fn ($query) => $query->where(fn ($id) => $id->where('public_id', $reference)->orWhere('uuid', $reference)))
            ->latest()->first();
        if (!$proof) {
            throw new HttpResponseException(response()->json(['error' => 'A photo for this activity and driver is required.'], 422));
        }
        return $proof;
    }

    public function assign(Order $order, Driver $driver): void
    {
        $this->atomic($order->company_uuid, function () use ($order, $driver) {
            $order->refresh();
            if (in_array($order->status, self::TERMINAL, true)) {
                $this->conflict('Finished orders cannot be reassigned.');
            }
            if ($order->driver_assigned_uuid !== $driver->uuid) {
                $order->assignDriver($driver);
            }
        }, $order->getConnectionName());
    }

    public function reconcile(string $company, string $connection): void
    {
        $this->promoteNextOrders($company, $connection);
        $orders = $this->active(Order::on($connection)->withoutGlobalScopes()
            ->where('company_uuid', $company)->where('type', 'mandaditos')->whereNotNull('driver_assigned_uuid'))
            ->orderBy('uuid')->get();
        foreach ($orders->groupBy('driver_assigned_uuid') as $rows) {
            if ($rows->count() > 1) {
                $this->conflict('Driver already has an active Mandaditos order.');
            }
        }
        $drivers = Driver::on($connection)->withoutGlobalScopes()->where('company_uuid', $company)
            ->whereNull('deleted_at')->orderBy('uuid')->get();
        foreach ($drivers as $driver) {
            $active = $orders->firstWhere('driver_assigned_uuid', $driver->uuid);
            $oldMandaditos = $driver->current_job_uuid && Order::on($connection)->withoutGlobalScopes()
                ->whereKey($driver->current_job_uuid)->where('type', 'mandaditos')->exists();
            if ($active || $oldMandaditos) {
                Driver::on($connection)->withoutGlobalScopes()->whereKey($driver->uuid)
                    ->update(['current_job_uuid' => $active?->uuid]);
            }
        }
    }

    private function nextOrderReservation(Order $order)
    {
        return $order->getConnection()->table('mandaditos_next_orders')
            ->where('company_uuid', $order->company_uuid)->where('order_uuid', $order->uuid);
    }

    public function nextDriver(Order $order): ?Driver
    {
        $uuid = $this->nextOrderReservation($order)->value('driver_uuid');
        return $uuid ? Driver::on($order->getConnectionName())->withoutGlobalScopes()
            ->where('company_uuid', $order->company_uuid)->whereNull('deleted_at')->find($uuid) : null;
    }

    public function changeNextDriver(Order $order, ?Driver $driver): void
    {
        $this->atomic($order->company_uuid, function () use ($order, $driver) {
            $order->refresh();
            if (!$driver) {
                $this->nextOrderReservation($order)->delete();
                return;
            }
            if (!$this->canReserveNext($order)) {
                $this->conflict('Solo puedes poner en cola un borrador sin asignar ni despachar.');
            }
            $db = $order->getConnection();
            $driver = Driver::on($db->getName())->withoutGlobalScopes()->where('company_uuid', $order->company_uuid)
                ->whereNull('deleted_at')->lockForUpdate()->findOrFail($driver->uuid);
            if (!$driver->mandaditos_approved_at || $driver->user?->status !== 'active' || $driver->mandaditos_finance_blocked) {
                $this->conflict('El repartidor debe tener una cuenta activa, aprobada y sin bloqueo de cobranza.');
            }
            if ($db->table('mandaditos_next_orders')->where('company_uuid', $order->company_uuid)
                ->where('driver_uuid', $driver->uuid)->where('order_uuid', '!=', $order->uuid)->exists()) {
                $this->conflict('El repartidor ya tiene un siguiente pedido en cola.');
            }
            $db->table('mandaditos_next_orders')->updateOrInsert(
                ['company_uuid' => $order->company_uuid, 'order_uuid' => $order->uuid],
                ['driver_uuid' => $driver->uuid]
            );
        }, $order->getConnectionName());
    }

    public function canReserveNext(Order $order): bool
    {
        return $order->type === 'mandaditos' && $order->status === 'created' && !$order->dispatched &&
            !$order->started && !$order->driver_assigned_uuid && !$order->deleted_at;
    }

    private function promoteNextOrders(string $company, string $connection): void
    {
        $db = (new Order())->setConnection($connection)->getConnection();
        $reservations = $db->table('mandaditos_next_orders')->where('company_uuid', $company)->orderBy('driver_uuid')->get();
        foreach ($reservations as $reservation) {
            $driver = Driver::on($connection)->withoutGlobalScopes()->where('company_uuid', $company)
                ->whereNull('deleted_at')->lockForUpdate()->find($reservation->driver_uuid);
            $order = Order::on($connection)->withoutGlobalScopes()->where('company_uuid', $company)
                ->lockForUpdate()->find($reservation->order_uuid);
            $queued = $db->table('mandaditos_next_orders')->where('company_uuid', $company)->where('order_uuid', $reservation->order_uuid);
            if (!$driver || !$order || !$this->canReserveNext($order)) {
                $queued->delete();
            } elseif ($this->eligible($driver, $order->uuid)) {
                $queued->delete();
                $order->assignDriver($driver, silent: true);
            }
        }
    }

    public function conflict(string $message): never
    {
        $response = response()->json(['error' => $message], 409);
        foreach (array_keys($this->contexts) as $key) {
            $this->refusals[$key] = $response;
        }
        throw new HttpResponseException($response);
    }
}
