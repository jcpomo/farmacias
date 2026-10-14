<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('guarda el registro en el cliente del contexto con created_at y sin updated_at', function () {
    $this->travelTo(Carbon::parse('2026-10-13 09:00:00', 'UTC'));
    $tenant = makeTenant();

    $log = makeAuditLog($tenant, ['changes' => ['city' => ['old' => 'Valencia', 'new' => 'Alicante']]]);

    expect($log->tenant_id)->toBe($tenant->id)
        ->and($log->created_at?->toIso8601String())->toBe('2026-10-13T09:00:00+00:00')
        ->and($log->changes)->toBe(['city' => ['old' => 'Valencia', 'new' => 'Alicante']])
        ->and(DB::getSchemaBuilder()->hasColumn('audit_logs', 'updated_at'))->toBeFalse();
});

it('sin cliente en el contexto no se puede consultar ni crear', function () {
    expect(fn () => AuditLog::query()->count())->toThrow(MissingTenantContextException::class)
        ->and(fn () => AuditLog::query()->create(['actor_name' => 'X', 'event' => 'auth.login', 'subject_type' => 'auth', 'subject_label' => 'X']))
        ->toThrow(MissingTenantContextException::class);
});

it('no se puede modificar ni borrar un registro por instancia; las consultas sí borran', function () {
    $tenant = makeTenant();
    $log = makeAuditLog($tenant);

    inTenant($tenant, function () use ($log): void {
        expect(fn () => $log->forceFill(['actor_name' => 'Otro'])->save())->toThrow(LogicException::class, 'no se pueden modificar')
            ->and(fn () => $log->delete())->toThrow(LogicException::class, 'no se pueden borrar');
    });

    expect(DB::table('audit_logs')->where('id', $log->id)->value('actor_name'))->toBe('Olga Pérez');

    inTenant($tenant, fn () => AuditLog::query()->whereKey($log->id)->delete());

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('el catálogo de eventos de la especificación tiene una etiqueta para cada evento', function () {
    $catalog = [
        'pharmacy.created', 'pharmacy.updated', 'pharmacy.deleted',
        'user.created', 'user.updated', 'user.role_changed', 'user.pharmacies_changed', 'user.centers_changed',
        'user.activated', 'user.deactivated', 'user.deleted', 'user.invitation_resent', 'user.password_changed',
        'user.two_factor_enabled', 'user.two_factor_disabled', 'user.two_factor_reset',
        'role.created', 'role.updated', 'role.permissions_changed', 'role.deleted',
        'center.created', 'center.updated', 'center.status_changed', 'center.technicians_changed', 'center.trashed',
        'center.restored', 'center.force_deleted',
        'shipment.created', 'shipment.updated', 'shipment.published', 'shipment.departed', 'shipment.delivered',
        'shipment.failed', 'shipment.returned', 'shipment.cancelled', 'shipment.driver_changed', 'shipment.trashed',
        'shipment.restored', 'shipment.force_deleted',
        'incident.created', 'incident.updated', 'incident.started', 'incident.resolved', 'incident.reopened', 'incident.deleted',
        'auth.login', 'auth.login_failed', 'auth.two_factor_failed',
        'tenant.exported',
    ];
    $events = (array) config('gesfar.audit.events');

    expect(array_keys($events))->toBe($catalog)
        ->and(AuditLog::eventLabel('shipment.delivered'))->toBe('Albarán entregado')
        ->and(AuditLog::eventLabel('desconocido.evento'))->toBe('desconocido.evento');

    foreach ($events as $event => $label) {
        expect($label)->toBeString()->not->toBe('')
            ->and(in_array(explode('.', (string) $event)[0], AuditLog::SUBJECT_TYPES, true))->toBeTrue("{$event} no tiene un tipo de ficha válido");
    }
});

it('los tipos de ficha y la retención salen de la configuración', function () {
    expect(array_keys((array) config('gesfar.audit.subject_types')))->toBe(AuditLog::SUBJECT_TYPES)
        ->and(AuditLog::SUBJECT_TYPES)->toBe(['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth', 'tenant'])
        ->and(config('gesfar.audit.retention_days'))->toBe(730);
});
