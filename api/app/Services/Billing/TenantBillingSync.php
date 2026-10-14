<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Subscription;

final class TenantBillingSync
{
    public function __construct(private readonly BillingLifecycle $lifecycle) {}

    /**
     * Recalcula el estado de cobro del cliente a partir de todas sus suscripciones locales (ya actualizadas por Cashier).
     */
    public function syncFromLocalSubscriptions(Tenant $tenant): void
    {
        DB::transaction(function () use ($tenant): void {
            // Se decide sobre el estado actual de la fila, bloqueada frente a gesfar:expire-trials y las acciones de plataforma.
            $row = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $tenant->setRawAttributes($row->getAttributes(), true);

            $this->syncLocked($tenant);
        });
    }

    /**
     * Eventos de suscripción fuera de orden (hito 7, §4.5): Stripe no garantiza el orden de entrega. Un evento cuyo
     * `created` es anterior al último aplicado a esa suscripción se ignora (mismo segundo = se aplica). Se llama desde
     * el webhook, dentro de su transacción y ANTES de que Cashier escriba la suscripción local; bloquea su fila.
     *
     * @param  array<string, mixed>  $payload
     */
    public function isStaleSubscriptionEvent(array $payload): bool
    {
        [$subscriptionId, $createdAt] = $this->eventMoment($payload);

        if ($subscriptionId === null || $createdAt === null) {
            return false;
        }

        $last = DB::table('subscriptions')->where('stripe_id', $subscriptionId)->lockForUpdate()->value('stripe_event_at');

        return is_string($last) && $createdAt->lt(Carbon::parse($last, 'UTC'));
    }

    /**
     * Guarda el `created` del evento recién aplicado (nunca retrocede).
     *
     * @param  array<string, mixed>  $payload
     */
    public function rememberSubscriptionEvent(array $payload): void
    {
        [$subscriptionId, $createdAt] = $this->eventMoment($payload);

        if ($subscriptionId === null || $createdAt === null) {
            return;
        }

        DB::table('subscriptions')
            ->where('stripe_id', $subscriptionId)
            ->where(fn (Builder $query) => $query->whereNull('stripe_event_at')->orWhere('stripe_event_at', '<', $createdAt))
            ->update(['stripe_event_at' => $createdAt]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string|null, 1: Carbon|null}
     */
    private function eventMoment(array $payload): array
    {
        $object = $payload['data']['object'] ?? null;
        $id = is_array($object) && is_string($object['id'] ?? null) ? $object['id'] : null;
        $created = $payload['created'] ?? null;

        return [$id, is_int($created) ? Carbon::createFromTimestampUTC($created) : null];
    }

    private function syncLocked(Tenant $tenant): void
    {
        if ($tenant->billing_status === BillingStatus::Complimentary) {
            return;
        }

        $subscriptions = $tenant->subscriptions()->with('items')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->filter(fn ($subscription): bool => $subscription instanceof Subscription && ! $subscription->ended());

        $active = $subscriptions->first(fn (Subscription $s): bool => in_array($s->stripe_status, ['active', 'trialing'], true));
        $pastDue = $subscriptions->first(fn (Subscription $s): bool => $s->stripe_status === 'past_due');
        $pending = $subscriptions->contains(fn (Subscription $s): bool => in_array($s->stripe_status, ['incomplete', 'paused'], true));

        if ($active instanceof Subscription) {
            $this->applyLimits($tenant, $this->quantitiesFromItems($active));
            $this->lifecycle->transition($tenant, BillingStatus::Active);
        } elseif ($pastDue instanceof Subscription) {
            $this->applyLimits($tenant, $this->quantitiesFromItems($pastDue));
            $this->lifecycle->transition($tenant, BillingStatus::PastDue);
        } elseif ($pending) {
            // Checkout en curso: sin cambios.
        } elseif ($tenant->billing_status === BillingStatus::Trialing && $tenant->trial_ends_at?->isFuture()) {
            // Un primer Checkout fallido o abandonado no termina una prueba válida.
        } else {
            $this->lifecycle->expire($tenant);
        }

        $this->reportDuplicateSubscriptions($tenant);
    }

    public function applyLimits(Tenant $tenant, PlanQuantities $plan): void
    {
        $tenant->forceFill([
            'max_pharmacies' => $plan->pharmacies,
            'max_centers' => $plan->centers,
            'max_users' => $plan->users,
        ])->save();
    }

    public function quantitiesFromItems(Subscription $subscription): PlanQuantities
    {
        $byPrice = [];
        foreach ($subscription->items as $item) {
            $byPrice[(string) $item->getAttribute('stripe_price')] = (int) ($item->getAttribute('quantity') ?? 0);
        }

        $quantity = fn (string $resource): int => $byPrice[(string) config("gesfar.billing.prices.{$resource}")] ?? 0;

        return new PlanQuantities($quantity('pharmacies'), $quantity('centers'), $quantity('users'));
    }

    /**
     * Dos Checkouts en paralelo pueden dejar al cliente con varias suscripciones vivas: se avisa para revisarlo.
     */
    private function reportDuplicateSubscriptions(Tenant $tenant): void
    {
        $live = $tenant->subscriptions()
            ->whereNotIn('stripe_status', ['canceled', 'incomplete_expired'])
            ->get()
            ->filter(fn ($subscription): bool => $subscription instanceof Subscription && ! $subscription->ended())
            ->count();

        if ($live > 1) {
            report(new \RuntimeException("Cliente {$tenant->id} con varias suscripciones activas en Stripe"));
        }
    }
}
