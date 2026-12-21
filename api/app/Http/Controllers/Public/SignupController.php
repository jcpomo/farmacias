<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Public\SignupRequest;
use App\Models\TenantConsent;
use App\Services\Platform\TenantProvisioningService;
use App\Support\Http\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SignupController extends Controller
{
    private const MESSAGE = 'Cuenta creada. Revisa tu email para crear tu contraseña y empezar tu prueba de 15 días.';

    public function store(SignupRequest $request, TenantProvisioningService $provisioning): JsonResponse
    {
        if (filled($request->input('website'))) {
            return response()->json(['data' => ['message' => self::MESSAGE]], 201);
        }

        $v = $request->validated();

        DB::transaction(function () use ($v, $request, $provisioning): void {
            $tenant = $provisioning->provision([
                'tenant' => [
                    'name' => $v['tenant']['name'],
                    'cif' => $v['tenant']['cif'] ?? null,
                    'contact_email' => $v['owner']['email'],
                    'contact_phone' => $v['pharmacy']['phone'] ?? null,
                ],
                'pharmacy' => $v['pharmacy'],
                'owner' => $v['owner'],
                'plan' => $v['plan'],
                'mode' => 'trial',
            ]);

            TenantConsent::query()->create([
                'tenant_id' => $tenant->id,
                'terms_accepted_at' => now(),
                'privacy_accepted_at' => now(),
                'ip' => ClientIp::for($request),
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            ]);
        });

        return response()->json(['data' => ['message' => self::MESSAGE]], 201);
    }
}
