<?php

namespace App\Http\Controllers;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

class MandaditosOrderController extends OrderController
{
    public function dispatchOrder(string $id)
    {
        $order = $this->findOrder($id);
        if ($order->type === 'mandaditos') {
            app(\App\Services\MandaditosRates::class)->requireConfirmation($order);
        }
        return parent::dispatchOrder($id);
    }

    protected function resolveServiceQuote(Request $request): ?\Fleetbase\FleetOps\Models\ServiceQuote
    {
        if ($request->route('id') && is_string($request->route('id'))) {
            $order = $this->findOrder($request->route('id'));
            if ($order->type === 'mandaditos') {
                return null;
            }
        } elseif ($this->resolveOrderConfig($request->only(['type', 'order_config']))?->key === 'mandaditos') {
            return null;
        }
        return parent::resolveServiceQuote($request);
    }

    public function update($id, \Fleetbase\FleetOps\Http\Requests\UpdateOrderRequest $request)
    {
        if ($request->boolean('dispatch') && $this->findOrder($id)->type === 'mandaditos') {
            return response()->apiError('Guarda el pedido, confirma la tarifa y usa la acción de despacho.', 409);
        }
        return parent::update($id, $request);
    }

    use \App\Http\Controllers\Concerns\UsesMandaditosTransaction;

    public function query(Request $request)
    {
        $driver = \Fleetbase\FleetOps\Support\DriverToken::driver($request);
        if ($driver && $this->nearbyDriverUuid($request) &&
            !app(\App\Services\MandaditosLogistics::class)->eligible($driver)) {
            $scopes = Order::getAllGlobalScopes();
            Order::addGlobalScope('mandaditos-ineligible-offers', fn ($query) => $query->where('orders.type', '!=', 'mandaditos'));
            try {
                return parent::query($request);
            } finally {
                Order::setAllGlobalScopes($scopes);
            }
        }
        return parent::query($request);
    }

    public function getNextActivity(string $id, Request $request)
    {
        $order = $this->findOrder($id);
        if ($order->type !== 'mandaditos') {
            return parent::getNextActivity($id, $request);
        }

        // Mandaditos uses one order-level shopping flow rather than a separate
        // delivery flow for each service stop in the generic payload.
        $current = $order->config()->activities()->firstWhere('code', $order->status);
        $codes = $current ? (array) $current->get('activities', []) : [];
        $activities = $order->config()->activities()
            ->filter(fn ($activity) => in_array($activity->code, $codes, true))
            ->reject(fn ($activity) => in_array($activity->code, ['dispatched', 'started'], true))
            ->map(function ($activity) {
                if (in_array($activity->code, ['purchased', 'completed'], true)) {
                    $activity->set('require_pod', true);
                    $activity->set('pod_method', 'photo');
                }
                return $activity->serialize();
            })->values();

        return response()->json($activities);
    }

    public function capturePhoto(Request $request, string $id, ?string $subjectId = null)
    {
        $order = $this->findOrder($id);
        if ($order->type === 'mandaditos') {
            $proof = app(\App\Services\MandaditosEvidence::class)->capture($order, $request, $subjectId);
            return $this->proofResource($proof);
        }
        return parent::capturePhoto($request, $id, $subjectId);
    }

    public function updateActivity($id, Request $request)
    {
        $order = $id instanceof Order ? $id : $this->findOrder($id);
        if ($order->type !== 'mandaditos') {
            return parent::updateActivity($id, $request);
        }

        $code = $request->input('activity.code');
        if ($code === $order->status) {
            return new \Fleetbase\FleetOps\Http\Resources\v1\Order($order);
        }
        $domain = app(\App\Services\MandaditosLogistics::class);
        $domain->transition($order, $order->status, (string) $code);
        $configured = $order->config()->activities()->firstWhere('code', $code);
        if (!$configured) {
            return response()->apiError('Unknown activity.', 422);
        }

        $request->merge(['activity' => $configured->serialize()]);
        if (in_array($code, ['purchased', 'completed'], true)) {
            $request->validate(['proof' => 'nullable|string|max:80']);
            $proof = $domain->proofFor($order, $code, $request->input('proof'));
            $request->merge(['proof' => $proof->public_id]);
        }
        $response = parent::updateActivity($id, $request);
        if ($response instanceof \Fleetbase\FleetOps\Http\Resources\v1\Order &&
            in_array($code, ['at_store', 'shopping', 'purchased', 'enroute'], true) &&
            $this->payloadUsesServiceStopActivity($order->payload) && $order->refresh()->status !== $code) {
            // Fleet-Ops records these activities at the stop. Mandaditos also advances the order-wide lifecycle.
            $order->updateActivity($configured, $request->input('proof'));
            return new \Fleetbase\FleetOps\Http\Resources\v1\Order($order->refresh());
        }
        return $response;
    }

    public function completeOrder(string $id)
    {
        $order = $this->findOrder($id);
        if ($order->type !== 'mandaditos') {
            return parent::completeOrder($id);
        }

        $activity = $order->config()->activities()->firstWhere('code', 'completed');
        return $this->updateActivity($order, new Request(['activity' => $activity->serialize()]));
    }

    public function startOrder(string $id, Request $request)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException) {
            return response()->apiError('Order resource not found.', 404);
        }

        if ($order->type !== 'mandaditos') {
            return parent::startOrder($id, $request);
        }

        $driver = $this->signedInDriver($order->company_uuid);
        $requested = $request->input('assign');
        if ($driver && $requested && $driver->public_id !== $requested) {
            return response()->apiError('You can only accept orders for yourself.', 403);
        }

        $candidate = $driver
            ?? (is_string($requested) ? $this->findAdhocDriver($requested) : $order->driverAssigned);
        if (!$candidate || $candidate->company_uuid !== $order->company_uuid) {
            return response()->apiError('Driver not found.', 404);
        }

        return app(\App\Services\MandaditosLogistics::class)->atomic($order->company_uuid, function () use ($id, $request, $order, $candidate) {
            $order->refresh();
            $candidate->refresh();
            $domain = app(\App\Services\MandaditosLogistics::class);
            if (in_array($order->status, $domain::TERMINAL, true)) {
                $domain->conflict('Order has finished.');
            }
            if ($order->started && $order->driver_assigned_uuid === $candidate->uuid) {
                return new \Fleetbase\FleetOps\Http\Resources\v1\Order($order);
            }
            if (!$domain->eligible($candidate, $order->uuid)) {
                $domain->conflict('Driver is not eligible or already has an active order.');
            }
            if ($order->driver_assigned_uuid && $order->driver_assigned_uuid !== $candidate->uuid) {
                $domain->conflict('Order is already assigned to another driver.');
            }
            return parent::startOrder($id, $request->merge(['assign' => $candidate->public_id]));
        }, $order->getConnectionName());
    }
}


