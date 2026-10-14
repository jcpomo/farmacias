<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('toma el autor de la sesión, copia los nombres, deduce el tipo del evento y guarda la IP', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    Sanctum::actingAs($owner);

    $log = inTenant($tenant, fn () => Audit::record('pharmacy.updated', $pharmacy, ['city' => ['old' => 'Valencia', 'new' => 'Alicante']]));

    expect($log->tenant_id)->toBe($tenant->id)
        ->and($log->actor_id)->toBe($owner->id)
        ->and($log->actor_name)->toBe('Olga Pérez')
        ->and($log->event)->toBe('pharmacy.updated')
        ->and($log->subject_type)->toBe('pharmacy')
        ->and($log->subject_id)->toBe($pharmacy->id)
        ->and($log->subject_label)->toBe('Farmacia Norte')
        ->and($log->changes)->toBe(['city' => ['old' => 'Valencia', 'new' => 'Alicante']])
        ->and($log->ip)->toBe('127.0.0.1');
});

it('el autor explícito manda sobre la sesión y sin cambios guarda changes null', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $other = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs($owner);

    $log = inTenant($tenant, fn () => Audit::record('pharmacy.created', $pharmacy, [], $other));

    expect($log->actor_id)->toBe($other->id)
        ->and($log->actor_name)->toBe('Luis Gil')
        ->and($log->changes)->toBeNull();
});

it('sin autor queda «Invitación pública»; con actorName, ese nombre y nunca el de la sesión', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());

    $public = inTenant($tenant, fn () => Audit::record('pharmacy.created', $pharmacy));
    Sanctum::actingAs($owner);
    $unknown = inTenant($tenant, fn () => Audit::record('auth.login_failed', $owner, actorName: Audit::UNKNOWN_ACTOR));

    expect([$public->actor_id, $public->actor_name])->toBe([null, 'Invitación pública'])
        ->and([$unknown->actor_id, $unknown->actor_name])->toBe([null, 'Desconocido'])
        ->and($unknown->subject_type)->toBe('auth')
        ->and($unknown->subject_id)->toBe($owner->id);
});

it('la etiqueta de cada tipo de ficha es su nombre o su código, y se puede forzar', function () {
    $s = incidentScenario();
    $shipment = makeShipment($s['tenant'], $s['pharmacy'], $s['center'], ['code' => 'ALB-2026-0007']);
    $incident = makeIncident($s['tenant'], $s['center'], $s['owner'], ['code' => 'INC-2026-0003']);

    $labels = inTenant($s['tenant'], function () use ($s, $shipment, $incident): array {
        $role = Role::query()->inCurrentTenant()->where('name', BaseRole::TECHNICIAN)->firstOrFail();

        return [
            Audit::record('user.updated', $s['technician'], [], $s['owner'])->subject_label,
            Audit::record('role.updated', $role, [], $s['owner'])->subject_label,
            Audit::record('center.updated', $s['center'], [], $s['owner'])->subject_label,
            Audit::record('shipment.updated', $shipment, [], $s['owner'])->subject_label,
            Audit::record('incident.updated', $incident, [], $s['owner'])->subject_label,
            Audit::record('pharmacy.deleted', $s['pharmacy'], [], $s['owner'], 'Farmacia antigua')->subject_label,
        ];
    });

    expect($labels)->toBe(['Ana Ruiz', 'Técnico', 'Residencia Los Olivos', 'ALB-2026-0007', 'INC-2026-0003', 'Farmacia antigua']);
});

it('un evento sin etiqueta o una ficha no prevista es un error de programación', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());

    inTenant($tenant, function () use ($pharmacy): void {
        expect(fn () => Audit::record('pharmacy.renamed', $pharmacy))->toThrow(LogicException::class, 'no tiene etiqueta')
            ->and(fn () => Audit::record('pharmacy.updated', new AuditLog))->toThrow(LogicException::class, 'no prevista');
    });

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('dentro de una transacción deshecha no queda registro', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());

    try {
        inTenant($tenant, fn () => DB::transaction(function () use ($pharmacy): void {
            Audit::record('pharmacy.deleted', $pharmacy);

            throw new RuntimeException('falla después de registrar');
        }));
    } catch (RuntimeException) {
    }

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('recordForUserTenant registra en el cliente del usuario e ignora a los usuarios sin cliente', function () {
    $tenant = makeTenant();
    $ana = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $admin = User::factory()->superadmin()->create();

    Audit::recordForUserTenant('auth.login', $ana, $ana);
    Audit::recordForUserTenant('auth.login', $admin, $admin);

    expect(DB::table('audit_logs')->count())->toBe(1)
        ->and(DB::table('audit_logs')->value('tenant_id'))->toBe($tenant->id)
        ->and(DB::table('audit_logs')->value('actor_name'))->toBe('Ana Ruiz');
});

it('AuditDiff solo incluye lo que cambia, sin valor para lo sensible y con fechas comparables', function () {
    $before = [
        'name' => 'Farmacia Norte', 'city' => 'Valencia', 'iban' => 'ES11', 'phone' => '600',
        'scheduled_at' => Carbon::parse('2026-10-20 10:00', 'Europe/Madrid'), 'systems' => ['A'], 'flag' => false,
    ];
    $after = [
        'name' => 'Farmacia Norte', 'city' => 'Alicante', 'iban' => 'ES22', 'phone' => '600',
        'scheduled_at' => Carbon::parse('2026-10-20 08:00', 'UTC'), 'systems' => ['A', 'B'], 'flag' => true,
    ];

    expect(AuditDiff::between($before, $after, ['name', 'city', 'scheduled_at', 'systems', 'flag', 'missing'], ['iban', 'phone']))->toBe([
        'city' => ['old' => 'Valencia', 'new' => 'Alicante'],
        'systems' => ['old' => ['A'], 'new' => ['A', 'B']],
        'flag' => ['old' => false, 'new' => true],
        'iban' => ['redacted' => true],
    ])
        ->and(AuditDiff::between($before, $before, ['name', 'city'], ['iban']))->toBe([])
        ->and(AuditDiff::normalize(Carbon::parse('2026-10-20 10:00', 'Europe/Madrid')))->toBe('2026-10-20T08:00:00+00:00');
});

it('AuditDiff::lists devuelve nombres añadidos y quitados ordenados, o null si no cambia nada', function () {
    expect(AuditDiff::lists([1 => 'Farmacia A', 2 => 'Farmacia B'], [2 => 'Farmacia B', 4 => 'Farmacia D', 3 => 'Farmacia C']))
        ->toBe(['added' => ['Farmacia C', 'Farmacia D'], 'removed' => ['Farmacia A']])
        ->and(AuditDiff::lists([1 => 'A'], [1 => 'A']))->toBeNull()
        ->and(AuditDiff::lists(['users.view' => 'Ver usuarios'], []))->toBe(['added' => [], 'removed' => ['Ver usuarios']]);
});
