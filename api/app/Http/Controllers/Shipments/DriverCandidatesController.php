<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\DriverCandidatesRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use Illuminate\Http\JsonResponse;

/**
 * Candidatos a conductor de una farmacia (selector del formulario). Sin paginar: son pocos por farmacia.
 */
class DriverCandidatesController extends Controller
{
    public function __invoke(DriverCandidatesRequest $request, DriverEligibility $drivers): JsonResponse
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $users = $drivers->candidates($request->pharmacyId(), $actor)
            ->orderBy('users.name')->orderBy('users.last_name')->orderBy('users.id')
            ->get();

        return response()->json(['data' => $users->map(fn (User $user): ?array => ShipmentResource::person($user))->values()->all()]);
    }
}
