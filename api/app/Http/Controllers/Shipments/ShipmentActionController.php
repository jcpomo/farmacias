<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\CancelShipmentRequest;
use App\Http\Requests\Shipments\DeliverShipmentRequest;
use App\Http\Requests\Shipments\DepartShipmentRequest;
use App\Http\Requests\Shipments\FailShipmentRequest;
use App\Http\Requests\Shipments\ReturnShipmentRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipments\ShipmentWorkflow;
use Illuminate\Http\Request;

/**
 * Acciones de estado. Cada una responde 200 con la ficha actualizada.
 */
class ShipmentActionController extends Controller
{
    public function __construct(private readonly ShipmentWorkflow $workflow) {}

    public function publish(Request $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->publish($shipment, $this->actor($request)));
    }

    public function depart(DepartShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->depart(
            $shipment,
            $this->actor($request),
            $request->occurredAt(),
            $request->roomTemp(),
            $request->coldChainTemp(),
        ));
    }

    public function deliver(DeliverShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->deliver($shipment, $this->actor($request), $request->delivery()));
    }

    public function fail(FailShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->fail($shipment, $this->actor($request), $request->reason()));
    }

    public function registerReturn(ReturnShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail(
            $this->workflow->markReturned($shipment, $this->actor($request), $request->reason(), $request->itemIds())
        );
    }

    public function cancel(CancelShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->cancel($shipment, $this->actor($request), $request->reason()));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
