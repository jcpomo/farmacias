<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Notifications\Billing\BillingNotification;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Notifications\Billing\PurgeWarningNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Services\Billing\BillingNotifier;
use App\Support\Permissions\BaseRole;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

function billingNotice(string $kind): BillingNotification
{
    return match ($kind) {
        'billing.trial_ending' => new TrialEndingNotification(3, Carbon::parse('2026-10-13 18:00:00', 'UTC')),
        'billing.payment_failed' => new PaymentFailedNotification,
        'billing.account_blocked' => new AccountBlockedNotification(Carbon::parse('2026-11-09 03:00:00', 'UTC')),
    };
}

dataset('avisos de facturación con campana', [
    'prueba' => ['billing.trial_ending', 'Tu periodo de prueba termina pronto', 'Te quedan 3 días de prueba. Activa tu suscripción para seguir usando Gesfar.'],
    'pago fallido' => ['billing.payment_failed', 'No hemos podido cobrar tu suscripción', 'Revisa o actualiza tu método de pago para no perder el acceso.'],
    'bloqueo' => ['billing.account_blocked', 'Tu cuenta está bloqueada', 'Activa tu suscripción antes del 9 de noviembre de 2026 para conservar tus datos.'],
]);

it('la campana lleva el texto del aviso y lleva a /suscripcion', function (string $kind, string $title, string $body) {
    expect(billingNotice($kind)->toDatabase(new User))->toBe([
        'kind' => $kind,
        'title' => $title,
        'body' => $body,
        'url' => '/suscripcion',
        'actor' => null,
        'subject' => null,
    ]);
})->with('avisos de facturación con campana');

it('van a la campana y al email por defecto, y solo a la campana con «Facturación» desactivado', function (string $kind) {
    $off = (new User)->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => false]]);

    expect(billingNotice($kind)->via(new User))->toBe(['database', 'mail'])
        ->and(billingNotice($kind)->via($off))->toBe(['database']);
})->with('avisos de facturación con campana');

it('el aviso de borrado próximo sigue siendo solo email y sale siempre', function () {
    $off = (new User)->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => false]]);

    expect((new PurgeWarningNotification(7, now()->addDays(7)))->via($off))->toBe(['mail']);
});

it('van en cola, cifrados, después del commit y con el cliente que fija notifyOwners', function () {
    Notification::fake();
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    app(BillingNotifier::class)->notifyOwners($tenant, 'payment_failed', 'in_1', new PaymentFailedNotification);

    Notification::assertSentTo($owner, PaymentFailedNotification::class, function (PaymentFailedNotification $n) use ($owner, $tenant): bool {
        $middleware = $n->middleware($owner, 'database');

        return $n instanceof ShouldQueue
            && $n instanceof ShouldBeEncrypted
            && $n->afterCommit === true
            && $n->tenantId === $tenant->id
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $tenant->id;
    });
});

it('un aviso de facturación sin cliente no se puede encolar', function () {
    expect(fn () => (new PaymentFailedNotification)->middleware(new User, 'database'))->toThrow(LogicException::class);
});

it('los recordatorios crean la campana de cada Titular una sola vez y con su cliente, lanzados sin contexto', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)->setTime(18, 0)]);
    $first = makeTenantUser($tenant, role: BaseRole::OWNER);
    $second = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $sent = recordSentNotifications();

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();

    $rows = DB::table('notifications')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('tenant_id')->map(fn ($id) => (int) $id)->unique()->all())->toBe([$tenant->id])
        ->and($rows->pluck('notifiable_id')->map(fn ($id) => (int) $id)->sort()->values()->all())->toBe(collect([$first->id, $second->id])->sort()->values()->all())
        ->and($rows->pluck('type')->unique()->all())->toBe([TrialEndingNotification::class])
        ->and(collect($sent->getArrayCopy())->where('channel', 'mail')->count())->toBe(2)
        ->and(collect($sent->getArrayCopy())->where('notifiable', $pharmacist->id)->count())->toBe(0);
});

it('un Titular con «Facturación» desactivado recibe la campana del bloqueo pero no el email', function () {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $owner->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => false]])->save();
    $sent = recordSentNotifications();

    $this->artisan('gesfar:expire-trials')->assertSuccessful();

    expect(DB::table('notifications')->where('notifiable_id', $owner->id)->where('type', AccountBlockedNotification::class)->count())->toBe(1)
        ->and(array_column($sent->getArrayCopy(), 'channel'))->toBe(['database']);
});

it('BillingNotification activa afterCommit en su constructor, también en una subclase sin constructor propio', function () {
    $bare = new class extends BillingNotification
    {
        /**
         * @return list<string>
         */
        public function via(object $notifiable): array
        {
            return ['mail'];
        }
    };

    expect($bare->afterCommit)->toBeTrue()
        ->and((new PaymentFailedNotification)->afterCommit)->toBeTrue()
        ->and((new TrialEndingNotification(3, now()->addDays(3)))->afterCommit)->toBeTrue()
        ->and((new AccountBlockedNotification(now()->addDays(30)))->afterCommit)->toBeTrue()
        ->and((new PurgeWarningNotification(7, now()->addDays(7)))->afterCommit)->toBeTrue();
});
