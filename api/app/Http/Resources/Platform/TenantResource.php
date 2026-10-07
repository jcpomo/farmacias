<?php

declare(strict_types=1);

namespace App\Http\Resources\Platform;

use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tenant
 */
class TenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'cif' => $this->cif,
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'status' => $this->status->value,
            'notes' => $this->notes,
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'billing_status' => $this->billing_status->value,
            'trial_ends_at' => $this->trial_ends_at?->toIso8601String(),
            'billing_blocked_at' => $this->billing_blocked_at?->toIso8601String(),
            'purge_scheduled_at' => $this->purge_scheduled_at?->toIso8601String(),
            'limits' => $this->limits()->toArray(),
            'has_stripe_customer' => $this->stripe_id !== null,
            'stripe_customer_url' => $this->stripe_id !== null ? config('gesfar.billing.stripe_dashboard_url').'/customers/'.$this->stripe_id : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'pharmacies_count' => $this->pharmacies_count ?? $this->pharmacies()->count(),
            'users_count' => $this->users_count ?? $this->users()->count(),
        ];
    }
}
