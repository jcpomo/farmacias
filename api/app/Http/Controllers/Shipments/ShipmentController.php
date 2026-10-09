<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\SaveShipmentRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipments\ShipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShipmentController extends Controller
{
    public function __construct(private readonly ShipmentService $shipments) {}

    public function store(SaveShipmentRequest $request): JsonResponse
    {
        $shipment = $this->shipments->create(
            $request->shipmentAttributes(),
            $request->itemRows(),
            $request->wantsPublish(),
            $this->actor($request),
        );

        return ShipmentResource::detail($shipment)->response()->setStatusCode(201);
    }

    /**
     * También un albarán de la papelera (la ruta lleva withTrashed): la ficha trae deleted_at y sus abilities a false.
     */
    public function show(Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($shipment);
    }

    public function update(SaveShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->shipments->update(
            $shipment,
            $request->shipmentAttributes(),
            $request->itemRows(),
            $request->wantsPublish(),
            $this->actor($request),
        ));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
