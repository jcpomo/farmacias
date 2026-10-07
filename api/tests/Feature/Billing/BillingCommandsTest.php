<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Notifications\Billing\PurgeWarningNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Services\Billing\BillingNotifier;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;

beforeEach(fn () => Notification::fake());

it('caduca las pruebas vencidas y deja las vigentes', function () {
    $vencida = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()]);
    $vigente = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDay()]);
    $owner = makeTenantUser($vencida, role: BaseRole::OWNER);

    $this->artisan('gesfar:expire-trials')->assertSuccessful();

    expect($vencida->refresh()->billing_status)->toBe(BillingStatus::Expired)
        ->and($vencida->purge_scheduled_at)->not->toBeNull()
        ->and($vigente->refresh()->billing_status)->toBe(BillingStatus::Trialing);
    Notification::assertSentTo($owner, AccountBlockedNotification::class);
});

it('avisa a 3 días y 1 día de prueba, una sola vez', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)->setTime(18, 0)]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 1);

    $this->travel(2)->days();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 2);
});

it('avisa a 7 días y a 1 día del borrado', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'expired', 'billing_blocked_at' => now()->subDays(23), 'purge_scheduled_at' => now()->addDays(7)->setTime(3, 0)]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    $this->travel(6)->days();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();

    Notification::assertSentToTimes($owner, PurgeWarningNotification::class, 2);
});

it('no avisa a otros días ni a cuentas activas', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(8)]);
    makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();

    Notification::assertNotSentTo($owner, TrialEndingNotification::class);
});

/** Notification fake cuyo primer envío falla (el resto funciona). */
function failFirstSend(): void
{
    Notification::swap(new class extends NotificationFake
    {
        private bool $thrown = false;

        public function send($notifiables, $notification)
        {
            if (! $this->thrown) {
                $this->thrown = true;

                throw new RuntimeException('fallo de envío');
            }

            parent::send($notifiables, $notification);
        }
    });
}

it('un cliente que falla no aborta los recordatorios del resto', function () {
    $this->travelTo(now('Europe/Madrid')->setTime(9, 0));
    $a = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);
    $b = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);
    makeTenantUser($a, role: BaseRole::OWNER);
    $ownerB = makeTenantUser($b, role: BaseRole::OWNER);
    failFirstSend();

    $this->artisan('gesfar:billing-reminders')->assertFailed();

    Notification::assertSentTo($ownerB, TrialEndingNotification::class);
    expect(DB::table('tenant_notices')->where('tenant_id', $a->id)->count())->toBe(0)
        ->and(DB::table('tenant_notices')->where('tenant_id', $b->id)->count())->toBe(1);
});

it('un cliente que falla no aborta la caducidad del resto', function () {
    $a = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()]);
    $b = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()]);
    makeTenantUser($a, role: BaseRole::OWNER);
    makeTenantUser($b, role: BaseRole::OWNER);
    failFirstSend();

    $this->artisan('gesfar:expire-trials')->assertFailed();

    expect($b->refresh()->billing_status)->toBe(BillingStatus::Expired);
});

it('si el envío falla no queda registrado el aviso y se puede reintentar', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    failFirstSend();
    $notifier = app(BillingNotifier::class);
    $notification = new AccountBlockedNotification(now()->addDays(30));

    expect(fn () => $notifier->notifyOwners($tenant, 'x', 'ref', $notification))->toThrow(RuntimeException::class)
        ->and(DB::table('tenant_notices')->where('tenant_id', $tenant->id)->count())->toBe(0)
        ->and($notifier->notifyOwners($tenant, 'x', 'ref', $notification))->toBeTrue();
    Notification::assertSentTo($owner, AccountBlockedNotification::class);
});
