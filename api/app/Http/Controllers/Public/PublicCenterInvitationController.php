<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCenterInvitation;
use App\Http\Requests\Centers\SubmitCenterInvitationRequest;
use App\Models\Pharmacy;
use App\Services\Centers\CenterInvitationService;
use App\Support\Centers\CenterOptions;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Se ejecuta siempre dentro del cliente de la invitación (middleware ResolveCenterInvitation).
 */
class PublicCenterInvitationController extends Controller
{
    public function __construct(
        private readonly CenterInvitationService $invitations,
        private readonly TenantContext $context,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $invitation = ResolveCenterInvitation::from($request);
        $pharmacies = $invitation->livePharmacies();

        if ($pharmacies->isEmpty()) {
            throw CenterInvitationService::expired();
        }

        return response()->json(['data' => [
            'tenant_name' => $this->context->tenant()->name,
            'pharmacies' => $pharmacies->map(fn (Pharmacy $pharmacy): array => ['name' => $pharmacy->name, 'city' => $pharmacy->city])->values()->all(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'options' => CenterOptions::forApi(),
        ]]);
    }

    public function store(SubmitCenterInvitationRequest $request): JsonResponse
    {
        $center = $this->invitations->complete(ResolveCenterInvitation::from($request), $request->centerAttributes());

        return response()->json(['data' => ['nombre_centro' => $center->nombre_centro]], 201);
    }
}
