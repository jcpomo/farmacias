<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingStatus;
use App\Enums\TenantStatus;
use App\Support\Billing\PlanQuantities;
use App\Support\Tenancy\TenantScope;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Billable;
use Laravel\Cashier\Subscription;

/**
 * @property TenantStatus $status
 * @property Carbon|null $suspended_at
 * @property Carbon|null $cancelled_at
 * @property BillingStatus $billing_status
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $billing_blocked_at
 * @property Carbon|null $purge_scheduled_at
 * @property int $max_pharmacies
 * @property int $max_centers
 * @property int $max_users
 */
class Tenant extends Model
{
    use Billable;

    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = ['name', 'cif', 'contact_email', 'contact_phone', 'notes'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'active', 'billing_status' => 'trialing'];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'suspended_at' => 'datetime',
            'billing_status' => BillingStatus::class,
            'cancelled_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'billing_blocked_at' => 'datetime',
            'purge_scheduled_at' => 'datetime',
            'max_pharmacies' => 'integer',
            'max_centers' => 'integer',
            'max_users' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === TenantStatus::Active;
    }

    public function billingAllowsAccess(): bool
    {
        return $this->billing_status->allowsAccess();
    }

    public function hasActiveSubscription(): bool
    {
        return $this->subscribed('default');
    }

    /**
     * Hay una suscripción todavía viva en Stripe (aunque esté impagada o incompleta).
     */
    public function hasLiveSubscription(): bool
    {
        return $this->subscriptions()
            ->whereNotIn('stripe_status', ['canceled', 'incomplete_expired'])
            ->get()
            ->contains(fn ($subscription): bool => $subscription instanceof Subscription && ! $subscription->ended());
    }

    public function stripeEmail(): ?string
    {
        return $this->billing_email ?? $this->contact_email;
    }

    public function stripeName(): ?string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function taxRates(): array
    {
        $rate = config('gesfar.billing.tax_rate_id');

        return is_string($rate) && $rate !== '' ? [$rate] : [];
    }

    /**
     * Uso exclusivo de la plataforma: quita el scope de cliente porque la FK ya limita los resultados.
     *
     * @return HasMany<Pharmacy, $this>
     */
    public function pharmacies(): HasMany
    {
        return $this->hasMany(Pharmacy::class)->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function limits(): PlanQuantities
    {
        return new PlanQuantities($this->max_pharmacies, $this->max_centers, $this->max_users);
    }
}
