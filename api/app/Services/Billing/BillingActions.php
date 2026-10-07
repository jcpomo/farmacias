<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Models\Tenant;

/**
 * Reglas de qué acciones de facturación puede hacer el cliente. Las usan los endpoints (para rechazarlas)
 * y el resumen de GET /billing (para que la web pinte los botones sin repetir las reglas).
 */
final class BillingActions
{
    /**
     * Motivo por el que no puede abrir un Checkout, o null si puede.
     */
    public function checkoutBlocker(Tenant $tenant): ?string
    {
        if ($tenant->billing_status === BillingStatus::Complimentary) {
            return 'Tu cuenta es de cortesía y no necesita suscripción.';
        }
        if ($tenant->hasLiveSubscription()) {
            return 'Ya tienes una suscripción en curso. Gestiónala desde «Facturas y método de pago» o «Cambiar plan».';
        }

        return null;
    }

    /**
     * Motivo por el que no puede cambiar el plan, o null si puede.
     */
    public function planChangeBlocker(Tenant $tenant): ?string
    {
        return $tenant->hasActiveSubscription() ? null : 'Activa tu suscripción para poder cambiar el plan.';
    }
}
