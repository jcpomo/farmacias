<?php

declare(strict_types=1);

use App\Contracts\BillingGateway;
use App\Exceptions\TenantHasLiveSubscription;
use App\Models\CenterInvitation;
use App\Models\File;
use App\Models\IncidentMention;
use App\Models\Pharmacy;
use App\Models\PlatformEvent;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\Tenant;
use App\Models\TenantConsent;
use App\Models\TenantSequence;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Files\FileStorage;
use App\Services\Purge\AuditPurger;
use App\Services\Purge\CentersPurger;
use App\Services\Purge\CoreTenantPurger;
use App\Services\Purge\IncidentsPurger;
use App\Services\Purge\PurgeResult;
use App\Services\Purge\TenantPurger;
use App\Services\Shipments\ShipmentEvidence;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBillingGateway;

function fullTenant(array $attributes = []): Tenant
{
    $tenant = makeTenant($attributes);
    $tenant->forceFill(['stripe_id' => 'cus_'.$tenant->id])->save();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $owner->createToken('web');
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner->pharmacies()->attach($pharmacy->id);
    TenantConsent::query()->create(['tenant_id' => $tenant->id, 'terms_accepted_at' => now(), 'privacy_accepted_at' => now()]);
    DB::table('tenant_notices')->insert(['tenant_id' => $tenant->id, 'type' => 'blocked', 'reference' => 'x', 'sent_at' => now()]);
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.$tenant->id, 'stripe_status' => 'canceled']);
    $email = $owner->email;
    DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'x', 'created_at' => now()]);
    DB::table('password_set_tokens')->insert(['email' => $email, 'token' => 'x', 'created_at' => now()]);
    Storage::disk('files')->put("tenants/{$tenant->id}/documentos/a.pdf", 'pdf');
    inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));
    $center = makeCenter($tenant, [$pharmacy]);
    $center->technicians()->attach($owner->id);

    inTenant($tenant, function () use ($pharmacy, $owner, $center): void {
        $invitation = CenterInvitation::factory()->used()->create(['pharmacy_ids' => [$pharmacy->id], 'created_by' => $owner->id, 'center_id' => $center->id]);
        $center->forceFill(['center_invitation_id' => $invitation->id])->save();
    });
    inTenant($tenant, fn () => app(FileStorage::class)->store($center, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));
    $trashed = makeCenter($tenant, [$pharmacy]);
    inTenant($tenant, fn () => $trashed->delete());

    // Albaranes (hito 5): uno entregado con todas sus tablas hijas, firma y foto, otro en la papelera y la secuencia.
    $delivered = makeShipment($tenant, $pharmacy, $center, ['status' => Shipment::STATUS_DELIVERED, 'driver_id' => $owner->id, 'created_by' => $owner->id]);
    inTenant($tenant, function () use ($delivered, $owner): void {
        DB::transaction(fn (): int => TenantSequence::next('shipments.2026'));
        $delivered->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]);
        $delivered->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => now(), 'is_out_of_range' => false, 'recorded_by' => $owner->id]);
        $delivered->locations()->create(['lat' => 39.47, 'lng' => -0.37, 'recorded_at' => now()]);
        ShipmentStatusHistory::record($delivered, null, Shipment::STATUS_DRAFT, $owner, null);
        app(ShipmentEvidence::class)->storeSignature($delivered, base64_decode(SIGNATURE_PNG_BASE64), 'María', null, now(), $owner);
        app(ShipmentEvidence::class)->storePhoto($delivered, UploadedFile::fake()->image('foto.jpg'), $owner);
    });
    $trashedShipment = makeShipment($tenant, $pharmacy, $center);
    inTenant($tenant, fn () => $trashedShipment->delete());

    // Avisos (hito 6A): uno de facturación y otro de albarán del Titular en la campana.
    makeBellNotification($owner, 'Tu prueba termina pronto');
    makeBellNotification($owner);

    // Incidencias (hito 6B): una con adjunto, un comentario con adjunto, una mención y la secuencia del año.
    $incident = makeIncident($tenant, $center, $owner);
    $comment = makeIncidentComment($incident, $owner);
    inTenant($tenant, function () use ($incident, $comment, $owner): void {
        DB::transaction(fn (): int => TenantSequence::next('incidents.2026'));
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => $comment->id, 'user_id' => $owner->id]);
        app(FileStorage::class)->store($incident, pdfUpload('parte.pdf'), File::CATEGORY_ATTACHMENT, $owner);
        app(FileStorage::class)->store($comment, pdfUpload('foto.pdf'), File::CATEGORY_ATTACHMENT, $owner);
    });

    // Auditoría (hito 6C): un registro del Titular.
    inTenant($tenant, fn () => Audit::record('pharmacy.created', $pharmacy, [], $owner));

    return $tenant;
}

/**
 * @return list<string>
 */
function tablesWith(string $column): array
{
    return collect(Schema::getTableListing(Schema::getCurrentSchemaListing(), false))->filter(fn (string $t) => Schema::hasColumn($t, $column))->values()->all();
}

it('borra todos los datos del cliente vencido y deja intactos los demás', function () {
    Storage::fake('files');
    $victim = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $other = fullTenant();
    $victimId = $victim->id;

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->find($victimId))->toBeNull();
    foreach (tablesWith('tenant_id') as $table) {
        expect(DB::table($table)->where('tenant_id', $victimId)->count())->toBe(0, "Quedan filas en {$table}");
    }
    foreach (tablesWith('team_id') as $table) {
        expect(DB::table($table)->where('team_id', $victimId)->count())->toBe(0, "Quedan filas en {$table}");
    }
    $survivor = fn (string $table, string $column = 'tenant_id') => DB::table($table)->where($column, $other->id)->count();
    expect($survivor('pharmacies'))->toBe(1)
        ->and($survivor('center_invitations'))->toBe(1)
        ->and($survivor('tenant_consents'))->toBe(1)
        ->and($survivor('tenant_notices'))->toBe(1)
        ->and($survivor('notifications'))->toBe(2)
        ->and($survivor('subscriptions'))->toBe(1)
        ->and($survivor('files'))->toBe(6)
        ->and($survivor('shipments'))->toBe(2)
        ->and($survivor('shipment_items'))->toBe(1)
        ->and($survivor('shipment_signatures'))->toBe(1)
        ->and($survivor('incidents'))->toBe(1)
        ->and($survivor('incident_comments'))->toBe(1)
        ->and($survivor('incident_mentions'))->toBe(1)
        ->and($survivor('audit_logs'))->toBe(1)
        ->and($survivor('tenant_sequences'))->toBe(2)
        ->and($survivor('centers'))->toBe(2)
        ->and(DB::table('center_pharmacy')->count())->toBe(2)
        ->and(DB::table('center_user')->count())->toBe(1)
        ->and(DB::table('pharmacy_user')->count())->toBe(1)
        ->and(DB::table('password_reset_tokens')->count())->toBe(1)
        ->and(DB::table('password_set_tokens')->count())->toBe(1);
    expect(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(Storage::disk('files')->exists("tenants/{$victimId}"))->toBeFalse()
        ->and(Storage::disk('files')->exists("tenants/{$other->id}/documentos/a.pdf"))->toBeTrue()
        ->and(User::query()->where('tenant_id', $other->id)->count())->toBe(1)
        ->and(Role::query()->where('team_id', $other->id)->count())->toBe(4)
        ->and(billing()->preparedTenants)->toBe([$victimId])
        ->and(PlatformEvent::query()->where('type', 'tenant_purged')->sole()->payload)->toBe(['tenant_id' => $victimId]);
});

it('no borra cuentas cuyo borrado aún no ha llegado ni cuentas no caducadas', function () {
    Storage::fake('files');
    fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDay()]);
    fullTenant(['billing_status' => 'active', 'purge_scheduled_at' => now()->subDay()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->count())->toBe(2);
});

it('si Stripe falla no borra nada para no seguir cobrando a una cuenta sin datos', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    app()->instance(BillingGateway::class, new class extends FakeBillingGateway
    {
        public function prepareForPurge(Tenant $tenant): void
        {
            throw new RuntimeException('Stripe caído');
        }
    });

    expect(fn () => app(TenantPurger::class)->purge($tenant))->toThrow(RuntimeException::class);
    expect(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

it('no borra si el cliente se reactivó tras cargarlo el comando', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $stale = Tenant::query()->findOrFail($tenant->id);
    DB::table('tenants')->where('id', $tenant->id)->update(['billing_status' => 'active', 'purge_scheduled_at' => null]);

    expect(app(TenantPurger::class)->purge($stale))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(Storage::disk('files')->exists("tenants/{$tenant->id}/documentos/a.pdf"))->toBeTrue()
        ->and(PlatformEvent::query()->count())->toBe(0);
});

it('no borra ni cancela si Stripe tiene una suscripción viva', function () {
    Storage::fake('files');
    Exceptions::fake();
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    billing()->liveSubscriptionsInStripe = 1;

    expect(app(TenantPurger::class)->purge($tenant))->toBe(PurgeResult::LiveSubscription)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(billing()->preparedTenants)->toBe([]);
    Exceptions::assertReported(TenantHasLiveSubscription::class);
});

it('borra un cliente sin stripe_id sin llamar a la pasarela', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    DB::table('tenants')->where('id', $tenant->id)->update(['stripe_id' => null]);

    expect(app(TenantPurger::class)->purge(Tenant::query()->findOrFail($tenant->id)))->toBe(PurgeResult::Purged)
        ->and(Tenant::query()->find($tenant->id))->toBeNull()
        ->and(billing()->preparedTenants)->toBe([]);
});

it('no borra si se pospuso el borrado tras cargar el cliente', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $stale = Tenant::query()->findOrFail($tenant->id);
    DB::table('tenants')->where('id', $tenant->id)->update(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(30)]);

    expect(app(TenantPurger::class)->purge($stale))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

it('no borra un cliente activo aunque tenga fecha de borrado pasada', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $stale = Tenant::query()->findOrFail($tenant->id);
    DB::table('tenants')->where('id', $tenant->id)->update(['billing_status' => 'active', 'purge_scheduled_at' => now()->subDay()]);

    expect(app(TenantPurger::class)->purge($stale))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull();
});

it('force omite solo la fecha: borra un caducado con fecha futura', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10)]);

    expect(app(TenantPurger::class)->purge($tenant, force: true))->toBe(PurgeResult::Purged)
        ->and(Tenant::query()->find($tenant->id))->toBeNull();
});

it('force no borra un cliente activo', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'active']);

    expect(app(TenantPurger::class)->purge($tenant, force: true))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull();
});

it('al borrar caduca en Stripe los Checkouts abiertos del cliente a través de la pasarela', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    expect(app(TenantPurger::class)->purge($tenant))->toBe(PurgeResult::Purged)
        ->and(billing()->preparedTenants)->toBe([$tenant->id])
        ->and(billing()->expiredCheckoutsFor)->toBe([$tenant->id]);
});

it('IncidentsPurger va antes de CentersPurger y de CoreTenantPurger', function () {
    $order = array_map(fn (object $purger): string => $purger::class, iterator_to_array(app()->tagged('gesfar.purgers'), false));
    $position = fn (string $class): int|false => array_search($class, $order, true);

    expect($position(IncidentsPurger::class))->not->toBeFalse()
        ->and($position(CentersPurger::class))->not->toBeFalse()
        ->and($position(CoreTenantPurger::class))->not->toBeFalse()
        ->and($position(IncidentsPurger::class))->toBeLessThan($position(CentersPurger::class))
        ->and($position(IncidentsPurger::class))->toBeLessThan($position(CoreTenantPurger::class));
});

it('AuditPurger va justo antes de CoreTenantPurger', function () {
    $order = array_map(fn (object $purger): string => $purger::class, iterator_to_array(app()->tagged('gesfar.purgers'), false));
    $position = fn (string $class): int|false => array_search($class, $order, true);

    expect($position(AuditPurger::class))->toBeInt()
        ->and($position(AuditPurger::class))->toBe($position(CoreTenantPurger::class) - 1);
});
