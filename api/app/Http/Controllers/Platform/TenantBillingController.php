<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Enums\BillingStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\DaysRequest;
use App\Http\Requests\Platform\ForcePurgeRequest;
use App\Http\Requests\Platform\PlanLimitsRequest;
use App\Http\Resources\Platform\TenantResource;
use App\Models\Tenant;
use App\Services\Billing\BillingLifecycle;
use App\Services\Billing\TenantBillingSync;
use App\Services\Export\ExportFailed;
use App\Services\Purge\PurgeResult;
use App\Services\Purge\TenantPurger;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanLimits;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class TenantBillingController extends Controller
{
    public function __construct(private readonly BillingLifecycle $lifecycle) {}

    public function extendTrial(DaysRequest $request, Tenant $tenant): TenantResource
    {
        $this->lifecycle->extendTrial($tenant, $request->integer('days'));

        return $this->resource($tenant);
    }

    public function complimentary(PlanLimitsRequest $request, Tenant $tenant, PlanLimits $limits): TenantResource
    {
        $limits->assertFits($tenant, $request->plan());
        $this->lifecycle->makeComplimentary($tenant, $request->plan());

        return $this->resource($tenant);
    }

    public function restartTrial(Tenant $tenant): TenantResource
    {
        $this->lifecycle->restartTrial($tenant);

        return $this->resource($tenant);
    }

    public function limits(PlanLimitsRequest $request, Tenant $tenant, PlanLimits $limits, TenantBillingSync $sync): TenantResource
    {
        if (! in_array($tenant->billing_status, [BillingStatus::Trialing, BillingStatus::Complimentary], true)) {
            throw ApiException::invalidTransition('Los límites de una suscripción de pago vienen de Stripe.');
        }

        $limits->assertFits($tenant, $request->plan());
        $sync->applyLimits($tenant, $request->plan());

        return $this->resource($tenant);
    }

    public function postponePurge(DaysRequest $request, Tenant $tenant): TenantResource
    {
        $this->lifecycle->postponePurge($tenant, $request->integer('days'));

        return $this->resource($tenant);
    }

    public function purge(ForcePurgeRequest $request, Tenant $tenant, TenantPurger $purger): Response
    {
        if ($tenant->billing_status !== BillingStatus::Expired) {
            throw ApiException::invalidTransition('Solo se puede borrar definitivamente una cuenta bloqueada.');
        }
        if ($request->string('confirm_name')->toString() !== $tenant->name) {
            throw ValidationException::withMessages(['confirm_name' => ['Escribe el nombre exacto del cliente para confirmar el borrado.']]);
        }

        try {
            $result = $purger->purge($tenant, force: true);
        } catch (ExportFailed $e) {
            report($e);

            throw new ApiException(ErrorCode::ExportFailed, 'No se ha podido exportar el cliente antes de borrarlo; no se ha borrado nada.', 500);
        }

        return match ($result) {
            PurgeResult::Purged => response()->noContent(),
            PurgeResult::StateChanged => throw ApiException::invalidTransition('El estado del cliente ha cambiado; vuelve a cargar la ficha.'),
            PurgeResult::LiveSubscription => throw new ApiException(ErrorCode::ResourceInUse, 'El cliente tiene una suscripción activa en Stripe; no se puede borrar.', 409),
        };
    }

    private function resource(Tenant $tenant): TenantResource
    {
        return new TenantResource($tenant->refresh()->loadCount(['pharmacies', 'users']));
    }
}
