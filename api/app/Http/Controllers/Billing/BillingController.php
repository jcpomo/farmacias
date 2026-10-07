<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Contracts\BillingGateway;
use App\Enums\BillingStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\ManageBillingRequest;
use App\Http\Requests\Billing\PlanRequest;
use App\Services\Billing\BillingSummary;
use App\Services\Billing\TenantBillingSync;
use App\Support\Billing\PlanLimits;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

class BillingController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly BillingSummary $summary,
        private readonly BillingGateway $gateway,
        private readonly PlanLimits $limits,
        private readonly TenantBillingSync $sync,
    ) {}

    public function show(ManageBillingRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->for($this->context->tenant())]);
    }

    public function checkout(PlanRequest $request): JsonResponse
    {
        $tenant = $this->context->tenant();

        if ($tenant->billing_status === BillingStatus::Complimentary) {
            throw ApiException::invalidTransition('Tu cuenta es de cortesía y no necesita suscripción.');
        }
        if ($tenant->hasLiveSubscription()) {
            throw ApiException::invalidTransition('Ya tienes una suscripción en curso. Gestiónala desde «Facturas y método de pago» o «Cambiar plan».');
        }

        $plan = $request->plan();
        $this->limits->assertFits($tenant, $plan);

        $minTrialEnd = now()->addHours((int) config('gesfar.billing.checkout_min_trial_hours'));
        $trialEnd = $tenant->trial_ends_at !== null && $tenant->trial_ends_at->greaterThan($minTrialEnd) ? $tenant->trial_ends_at : null;
        $front = config('gesfar.app.front_url');

        $url = $this->gateway->checkoutUrl($tenant, $plan, $trialEnd, $front.'/suscripcion?checkout=success', $front.'/suscripcion?checkout=cancel');

        return response()->json(['data' => ['url' => $url]]);
    }

    public function updatePlan(PlanRequest $request): JsonResponse
    {
        $tenant = $this->context->tenant();

        if (! $tenant->hasActiveSubscription()) {
            throw ApiException::invalidTransition('Activa tu suscripción para poder cambiar el plan.');
        }

        $plan = $request->plan();
        $this->limits->assertFits($tenant, $plan);
        $this->sync->applyLimits($tenant, $this->gateway->changePlan($tenant, $plan));

        return response()->json(['data' => $this->summary->for($tenant->refresh())]);
    }

    public function portal(ManageBillingRequest $request): JsonResponse
    {
        $tenant = $this->context->tenant();

        if ($tenant->stripe_id === null) {
            throw ApiException::invalidTransition('Todavía no tienes datos de facturación. Activa tu suscripción primero.');
        }

        return response()->json(['data' => ['url' => $this->gateway->portalUrl($tenant, config('gesfar.app.front_url').'/suscripcion')]]);
    }
}
