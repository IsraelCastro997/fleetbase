<?php

namespace App\Http\Controllers;

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverMatching;
use Illuminate\Http\Exceptions\HttpResponseException;

class MandaditosAdminOrderController extends OrderController
{
    use \App\Http\Controllers\Concerns\UsesMandaditosTransaction;

    public function createRecord(\Illuminate\Http\Request $request)
    {
        $input = $request->input('order');
        if (is_array($input)) {
            $config = \Fleetbase\FleetOps\Models\OrderConfig::resolveFromIdentifier([$input['order_config_uuid'] ?? null, $input['type'] ?? null]);
            if (($config?->key ?? $input['type'] ?? null) === 'mandaditos') {
                unset($input['service_quote'], $input['service_quote_uuid'], $input['purchase_rate_uuid']);
                $input['dispatched'] = false;
                $input['started'] = false;
                $request->merge(['order' => $input, 'service_quote' => null, 'service_quote_id' => null]);
            }
        }
        return parent::createRecord($request);
    }

    public function dispatchOrder(\Illuminate\Http\Request $request)
    {
        $order = $this->findOrderById($request->input('order'));
        if ($order?->type === 'mandaditos') {
            app(\App\Services\MandaditosRates::class)->requireConfirmation($order);
        }
        return parent::dispatchOrder($request);
    }

    #[\Fleetbase\Attributes\SkipAuthorizationCheck]
    public function bulkDispatch(\Fleetbase\FleetOps\Http\Requests\BulkDispatchRequest $request)
    {
        $orders = $this->ordersByUuid($request->input('ids'));
        foreach ($orders as $order) {
            abort_if($order->type === 'mandaditos', 409, 'Despacha individualmente los pedidos Mandaditos tras confirmar su tarifa.');
        }
        return parent::bulkDispatch($request);
    }

    protected function findOrderForSchedule(?string $id): ?Order
    {
        $order = parent::findOrderForSchedule($id);
        abort_if($order?->type === 'mandaditos', 409, 'Mandaditos orders are dispatched immediately.');

        return $order;
    }

    public function updateActivity(string $id, \Illuminate\Http\Request $request)
    {
        $order = $this->findOrderById($id);
        if ($order && $order->type === 'mandaditos') {
            return app(MandaditosOrderController::class)->updateActivity($order, $request);
        }
        return parent::updateActivity($id, $request);
    }

    public function capturePhoto(\Illuminate\Http\Request $request, string $id, ?string $subjectId = null)
    {
        $order = $this->findOrderById($id);
        if ($order && $order->type === 'mandaditos') {
            $proof = app(\App\Services\MandaditosEvidence::class)->capture($order, $request, $subjectId);
            return new \Fleetbase\FleetOps\Http\Resources\v1\Proof($proof);
        }
        if ($request->input('disk', config('filesystems.default')) === 'local') {
            $request->merge(['filesystems' => ['disks' => ['local' => ['bucket' => 'mandaditos-local']]]]);
        }

        return parent::capturePhoto($request, $id, $subjectId);
    }

    protected function assignDriverToOrders($orderUuids, Driver $driver): void
    {
        $scoped = $this->scopedToCompany(Order::whereIn('uuid', $orderUuids));
        if (!(clone $scoped)->where('type', 'mandaditos')->exists()) {
            parent::assignDriverToOrders($orderUuids, $driver);
            return;
        }

        foreach ($scoped->orderBy('uuid')->get() as $order) {
            app(\App\Services\MandaditosLogistics::class)->assign($order, $driver);
        }
    }

    protected function dispatchBulkAssignedDriverNotification(array $orderUuids, Driver $driver): void
    {
        $other = Order::whereIn('uuid', $orderUuids)->where('type', '!=', 'mandaditos')->pluck('uuid')->all();
        if ($other) {
            parent::dispatchBulkAssignedDriverNotification($other, $driver);
        }
    }
}
