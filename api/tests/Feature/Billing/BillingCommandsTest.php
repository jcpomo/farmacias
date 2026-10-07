<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Notifications\Billing\PurgeWarningNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;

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

it('avisa a 3 días y el último día de prueba, una sola vez', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)->setTime(18, 0)]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 1);

    $this->travel(3)->days();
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
