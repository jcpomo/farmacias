<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\StoreShipmentPhotoRequest;
use App\Http\Requests\Shipments\StoreTemperatureLogRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipments\ShipmentEvidence;
use Illuminate\Http\Request;

/**
 * Lecturas de temperatura y fotos sueltas. Responden 200 con la ficha actualizada.
 */
class ShipmentEvidenceController extends Controller
{
    public function __construct(private readonly ShipmentEvidence $evidence) {}

    public function temperature(StoreTemperatureLogRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->evidence->addTemperature(
            $shipment,
            $this->actor($request),
            $request->cooler(),
            $request->celsius(),
            $request->recordedAt(),
            $request->notes(),
        ));
    }

    public function photo(StoreShipmentPhotoRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->evidence->addPhoto($shipment, $this->actor($request), $request->photo()));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
