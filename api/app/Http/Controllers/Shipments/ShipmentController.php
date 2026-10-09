<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;

class ShipmentController extends Controller
{
    /**
     * También un albarán de la papelera (la ruta lleva withTrashed): la ficha trae deleted_at y sus abilities a false.
     */
    public function show(Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($shipment);
    }
}
