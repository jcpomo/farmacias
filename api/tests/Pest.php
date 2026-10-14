<?php

declare(strict_types=1);

use App\Contracts\BillingGateway;
use App\Contracts\CaptchaVerifier;
use App\Contracts\Geocoder;
use App\Models\AuditLog;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Models\Notification as BellNotification;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\Tenant;
use App\Models\TenantConsent;
use App\Models\TenantSequence;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\TwoFactorAuthenticator;
use App\Services\Files\FileStorage;
use App\Services\Shipments\ShipmentEvidence;
use App\Support\Notifications\BellData;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\TenantRoleProvisioner;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Database\Factories\CenterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeBillingGateway;
use Tests\Support\FakeCaptchaVerifier;
use Tests\Support\FakeGeocoder;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/**
 * @param  array<string, mixed>  $attributes
 */
function makeTenant(array $attributes = []): Tenant
{
    $tenant = Tenant::factory()->create($attributes);
    app(TenantRoleProvisioner::class)->provision($tenant);

    return $tenant;
}

/**
 * @param  list<string>  $permissions
 * @param  array<string, mixed>  $attributes
 */
function makeTenantUser(Tenant $tenant, array $permissions = [], ?string $role = null, array $attributes = []): User
{
    $user = User::factory()->for($tenant)->create($attributes);

    inTenant($tenant, function () use ($user, $permissions, $role): void {
        if ($role !== null) {
            $user->assignRole($role);
        }
        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }
    });

    return $user->fresh();
}

/**
 * @template T
 *
 * @param  callable(): T  $callback
 * @return T
 */
function inTenant(Tenant $tenant, callable $callback): mixed
{
    return app(TenantContext::class)->runAs($tenant, $callback);
}

function billing(): FakeBillingGateway
{
    /** @var FakeBillingGateway */
    return app(BillingGateway::class);
}

function geocoder(): FakeGeocoder
{
    /** @var FakeGeocoder */
    return app(Geocoder::class);
}

function captcha(): FakeCaptchaVerifier
{
    /** @var FakeCaptchaVerifier */
    return app(CaptchaVerifier::class);
}

/**
 * Fichero real (no `UploadedFile::fake()`): su MIME se detecta por el contenido, como en producción.
 */
function uploadWithContent(string $name, string $content): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'gesfar-upload-');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, null, null, true);
}

function pdfUpload(string $name = 'documento.pdf'): UploadedFile
{
    return uploadWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
}

/**
 * Centro con la ficha completa de la factoría (los 7 pasos válidos), atendido por las farmacias dadas.
 *
 * @param  list<Pharmacy>  $pharmacies
 * @param  array<string, mixed>  $attributes
 */
function makeCenter(Tenant $tenant, array $pharmacies = [], array $attributes = []): Center
{
    return inTenant($tenant, function () use ($pharmacies, $attributes): Center {
        $center = Center::factory()->create($attributes);
        $center->pharmacies()->attach(array_map(fn (Pharmacy $pharmacy): int => $pharmacy->id, $pharmacies));

        return $center;
    });
}

/**
 * Cuerpo válido de POST /centers: la ficha de CenterFactory::payload() con sus farmacias.
 *
 * @param  list<int>  $pharmacyIds
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function centerPayload(array $pharmacyIds, array $overrides = []): array
{
    return array_replace(CenterFactory::payload(), ['pharmacy_ids' => $pharmacyIds], $overrides);
}
/** PNG de 1×1 válido (firma de ejemplo). */
const SIGNATURE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

function signatureDataUri(): string
{
    return 'data:image/png;base64,'.SIGNATURE_PNG_BASE64;
}

/**
 * Albarán de la factoría (borrador sin conductor salvo que $attributes diga otra cosa).
 *
 * @param  array<string, mixed>  $attributes
 */
function makeShipment(Tenant $tenant, Pharmacy $pharmacy, Center $center, array $attributes = []): Shipment
{
    return inTenant($tenant, fn (): Shipment => Shipment::factory()->create([
        'pharmacy_id' => $pharmacy->id,
        'center_id' => $center->id,
        ...$attributes,
    ]));
}

/**
 * Cuerpo válido de POST/PUT /shipments (contrato del hito 5): nevera de ambiente marcada y una línea.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function shipmentPayload(int $pharmacyId, int $centerId, array $overrides = []): array
{
    return array_replace([
        'type' => 'residencia',
        'pharmacy_id' => $pharmacyId,
        'center_id' => $centerId,
        'driver_id' => null,
        'scheduled_at' => '2026-10-20T08:00:00+00:00',
        'num_packages' => 2,
        'num_containers' => 1,
        'container_serials' => 'C-1',
        'has_food_box' => false,
        'has_diapers' => true,
        'other_products' => null,
        'documentation_included' => true,
        'has_room_cooler' => true,
        'room_cooler_serial' => 'R-9',
        'has_cold_chain_cooler' => false,
        'cold_chain_cooler_serial' => null,
        'notes' => null,
        'items' => [[
            'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1',
            'expiry_date' => '2027-01-31', 'requires_cold_chain' => false, 'notes' => null,
        ]],
    ], $overrides);
}

/**
 * Aviso de campana ya guardado (como lo deja TenantDatabaseChannel) para probar endpoints, limpieza y purga.
 */
function makeBellNotification(User $user, string $title = 'Entrega fallida', ?CarbonInterface $createdAt = null, ?CarbonInterface $readAt = null): BellNotification
{
    $tenant = Tenant::query()->findOrFail($user->tenant_id);

    return inTenant($tenant, function () use ($user, $title, $createdAt, $readAt): BellNotification {
        $notification = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'Tests\\BellNotification',
            'data' => BellData::make('shipment.failed', $title, 'ALB-2026-0001 · Residencia Los Olivos', '/albaranes/1', ['id' => 7, 'name' => 'Ana Ruiz'], ['type' => 'shipment', 'id' => 1]),
            'read_at' => $readAt,
        ]);

        if ($createdAt !== null) {
            $notification->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
        }

        return $notification;
    });
}

/**
 * Envíos reales (sin Notification::fake, que ignora afterCommit): cada NotificationSent con su canal, clase y destinatario.
 *
 * @return ArrayObject<int, array{channel: string, notification: string, notifiable: mixed}>
 */
function recordSentNotifications(): ArrayObject
{
    /** @var ArrayObject<int, array{channel: string, notification: string, notifiable: mixed}> $sent */
    $sent = new ArrayObject;

    Event::listen(NotificationSent::class, function (NotificationSent $event) use ($sent): void {
        $sent[] = ['channel' => $event->channel, 'notification' => $event->notification::class, 'notifiable' => $event->notifiable->id ?? null];
    });

    return $sent;
}

/**
 * Cliente de las pruebas de incidencias: «Farmacia Norte» atiende «Residencia Los Olivos» ($center) y «Residencia El
 * Pinar» ($otherCenter). Olga Pérez es Titular; Luis Gil, Farmacéutico con la farmacia; Ana Ruiz, Técnica asignada a
 * Los Olivos; Eva Sanz, Técnica asignada solo a El Pinar (no ve Los Olivos).
 *
 * @return array{tenant: Tenant, pharmacy: Pharmacy, center: Center, otherCenter: Center, owner: User, pharmacist: User, technician: User, outsider: User}
 */
function incidentScenario(): array
{
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $center = makeCenter($tenant, [$pharmacy], ['nombre_centro' => 'Residencia Los Olivos']);
    $otherCenter = makeCenter($tenant, [$pharmacy], ['nombre_centro' => 'Residencia El Pinar']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $outsider = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Eva', 'last_name' => 'Sanz']);

    foreach ([$pharmacist, $technician, $outsider] as $user) {
        $user->pharmacies()->attach($pharmacy->id);
    }

    $technician->centers()->attach($center->id);
    $outsider->centers()->attach($otherCenter->id);

    return compact('tenant', 'pharmacy', 'center', 'otherCenter', 'owner', 'pharmacist', 'technician', 'outsider');
}

/**
 * Incidencia de la factoría (abierta) en $center, creada por $creator.
 *
 * @param  array<string, mixed>  $attributes
 */
function makeIncident(Tenant $tenant, Center $center, User $creator, array $attributes = []): Incident
{
    return inTenant($tenant, fn (): Incident => Incident::factory()->create([
        'center_id' => $center->id,
        'created_by' => $creator->id,
        'updated_by' => $creator->id,
        ...$attributes,
    ]));
}

/**
 * Entrada de la línea de tiempo (un comentario salvo que $attributes diga otro `type`), sin menciones ni avisos.
 *
 * @param  array<string, mixed>  $attributes
 */
function makeIncidentComment(Incident $incident, User $author, string $body = '<p>Comentario</p>', array $attributes = []): IncidentComment
{
    $tenant = Tenant::query()->findOrFail($incident->tenant_id);

    return inTenant($tenant, fn (): IncidentComment => $incident->timeline()->create([
        'user_id' => $author->id,
        'type' => IncidentComment::TYPE_COMMENT,
        'body' => $body,
        ...$attributes,
    ]));
}

/**
 * Registro de auditoría ya guardado (sin pasar por Audit::record) para probar la consulta, la limpieza y la purga.
 * Por defecto: «Olga Pérez» editó «Farmacia Norte».
 *
 * @param  array<string, mixed>  $attributes
 */
function makeAuditLog(Tenant $tenant, array $attributes = [], ?CarbonInterface $createdAt = null): AuditLog
{
    return inTenant($tenant, function () use ($attributes, $createdAt): AuditLog {
        $log = new AuditLog([
            'actor_id' => null,
            'actor_name' => 'Olga Pérez',
            'event' => 'pharmacy.updated',
            'subject_type' => 'pharmacy',
            'subject_id' => 1,
            'subject_label' => 'Farmacia Norte',
            'changes' => null,
            'ip' => '127.0.0.1',
            ...$attributes,
        ]);

        // Al insertar, Eloquent respeta un created_at ya puesto (no hay updated_at).
        if ($createdAt !== null) {
            $log->setAttribute('created_at', $createdAt);
        }

        $log->save();

        return $log;
    });
}

/**
 * Registros de auditoría del cliente (solo de un evento si se indica), por orden de creación.
 *
 * @return list<AuditLog>
 */
function auditEntries(Tenant $tenant, ?string $event = null): array
{
    return inTenant($tenant, fn (): array => array_values(AuditLog::query()
        ->when($event !== null, fn ($query) => $query->where('event', $event))
        ->orderBy('id')
        ->get()
        ->all()));
}

/**
 * Activa la verificación en dos pasos del usuario (secreto confirmado y 10 códigos de recuperación), sin pasar por la API.
 *
 * @return array{secret: string, recovery_codes: list<string>}
 */
function enableTwoFactor(User $user): array
{
    $auth = app(TwoFactorAuthenticator::class);
    $secret = $auth->generateSecret();
    $codes = $auth->generateRecoveryCodes();

    $user->forceFill([
        'two_factor_secret' => $secret,
        'two_factor_recovery_codes' => array_map(fn (string $code): string => Hash::make($code), $codes),
        'two_factor_confirmed_at' => now(),
        'two_factor_last_timestep' => null,
    ])->save();

    return ['secret' => $secret, 'recovery_codes' => $codes];
}

/** Código TOTP actual del secreto (el que mostraría la app de autenticación). */
function totp(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

/** Código de 6 cifras que no vale ahora (ni en la ventana de ±1 intervalo). */
function wrongTotp(string $secret): string
{
    foreach (['000000', '111111', '222222', '333333', '444444', '555555'] as $candidate) {
        if (app(Google2FA::class)->verifyKey($secret, $candidate, 1) === false) {
            return $candidate;
        }
    }

    throw new LogicException('No hay un código incorrecto disponible.');
}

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

/**
 * Cifrado con age simulado para las exportaciones: fija una clave pública de ejemplo y copia el ZIP tal cual en el
 * archivo de salida (así las pruebas pueden abrirlo). TenantExporter llama a
 * [age, --encrypt, -r, <clave>, -o, <salida>, <entrada>].
 */
function fakeAgeEncryption(): void
{
    config(['gesfar.export.age_recipient' => 'age1'.str_repeat('q', 58)]);

    Process::fake([
        '*age*' => function (PendingProcess $process) {
            /** @var list<string> $command */
            $command = $process->command;
            copy($command[6], $command[5]);

            return Process::result();
        },
    ]);
}

/**
 * Vuelve obligatoria la verificación en dos pasos (Super-administrador, Titular, `roles.manage`), desactivada por defecto
 * (`gesfar.app.two_factor_enforced`), para probar ese modo.
 */
function enforceTwoFactor(): void
{
    config(['gesfar.app.two_factor_enforced' => true]);
}
