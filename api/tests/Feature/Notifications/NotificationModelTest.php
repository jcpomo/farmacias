<?php

declare(strict_types=1);

use App\Models\Notification as BellNotification;
use App\Models\User;
use App\Notifications\Channels\TenantDatabaseChannel;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\SetPasswordNotification;
use App\Support\Notifications\BellData;
use App\Support\Notifications\NotificationPreferences;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Aviso mínimo, solo campana y sin cola, para probar el canal. */
final class PlainBellNotice extends BaseNotification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make('shipment.failed', 'Entrega fallida', 'ALB-2026-0001 · Residencia Los Olivos', '/albaranes/1', null, ['type' => 'shipment', 'id' => 1]);
    }
}

it('la tabla notifications lleva tenant_id con FK a tenants y los índices de la especificación', function () {
    expect(Schema::hasColumns('notifications', [
        'id', 'tenant_id', 'type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at', 'updated_at',
    ]))->toBeTrue();

    $indexes = collect(Schema::getIndexes('notifications'))->pluck('columns')->all();
    expect($indexes)->toContain(['notifiable_type', 'notifiable_id', 'read_at'])
        ->toContain(['tenant_id', 'created_at']);

    $foreign = collect(Schema::getForeignKeys('notifications'))->firstWhere('columns', ['tenant_id']);
    expect($foreign['foreign_table'] ?? null)->toBe('tenants')
        ->and(Schema::hasColumn('users', 'notification_preferences'))->toBeTrue();
});

it('el canal database de la aplicación es TenantDatabaseChannel', function () {
    expect(app(DatabaseChannel::class))->toBeInstanceOf(TenantDatabaseChannel::class);
});

it('guarda el aviso con el cliente del contexto y User::notifications() devuelve el modelo propio', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    inTenant($tenant, fn () => $user->notify(new PlainBellNotice));

    $row = inTenant($tenant, fn () => $user->notifications()->sole());
    expect($row)->toBeInstanceOf(BellNotification::class)
        ->and($row->tenant_id)->toBe($tenant->id)
        ->and($row->type)->toBe(PlainBellNotice::class)
        ->and($row->read_at)->toBeNull()
        ->and($row->data)->toEqual([
            'kind' => 'shipment.failed',
            'title' => 'Entrega fallida',
            'body' => 'ALB-2026-0001 · Residencia Los Olivos',
            'url' => '/albaranes/1',
            'actor' => null,
            'subject' => ['type' => 'shipment', 'id' => 1],
        ]);
});

it('sin cliente en el contexto no guarda nada y el modelo es fail-closed', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    expect(fn () => $user->notify(new PlainBellNotice))->toThrow(MissingTenantContextException::class)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(fn () => BellNotification::query()->count())->toThrow(MissingTenantContextException::class);
});

it('rechaza un destinatario de otro cliente aunque haya contexto', function () {
    $tenant = makeTenant();
    $other = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    expect(fn () => inTenant($other, fn () => $user->notify(new PlainBellNotice)))
        ->toThrow(LogicException::class, 'El aviso no corresponde al cliente del contexto.')
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('dos clientes seguidos en el mismo proceso guardan cada uno su tenant_id', function () {
    $a = makeTenant();
    $b = makeTenant();
    $ana = makeTenantUser($a, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($b, role: BaseRole::PHARMACIST);

    inTenant($a, fn () => $ana->notify(new PlainBellNotice));
    inTenant($b, fn () => $bruno->notify(new PlainBellNotice));

    expect((int) DB::table('notifications')->where('notifiable_id', $ana->id)->value('tenant_id'))->toBe($a->id)
        ->and((int) DB::table('notifications')->where('notifiable_id', $bruno->id)->value('tenant_id'))->toBe($b->id);
});

it('tenant_id no es asignable en bloque', function () {
    $notification = (new BellNotification)->fill(['tenant_id' => 99, 'type' => 'x']);

    expect($notification->isFillable('tenant_id'))->toBeFalse()
        ->and($notification->getAttribute('tenant_id'))->toBeNull()
        ->and($notification->type)->toBe('x');
});

it('BellData exige una ruta interna de la web', function (string $url) {
    expect(fn () => BellData::make('shipment.failed', 'T', 'B', $url, null, null))->toThrow(InvalidArgumentException::class);
})->with(['https://evil.example/x', '//evil.example', 'albaranes/1', '']);

it('BellData::actor lleva el id y el nombre completo', function () {
    $user = (new User)->forceFill(['id' => 3, 'name' => 'Ana', 'last_name' => 'Ruiz']);

    expect(BellData::actor($user))->toBe(['id' => 3, 'name' => 'Ana Ruiz']);
});

it('sin preferencias guardadas todos los emails están activados', function () {
    $user = new User;

    expect(NotificationPreferences::wantsMail($user, 'shipments'))->toBeTrue()
        ->and(NotificationPreferences::wantsMail($user, 'billing'))->toBeTrue();
});

it('un grupo desactivado no recibe email y un grupo desconocido es un error', function () {
    $user = (new User)->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]]);

    expect(NotificationPreferences::wantsMail($user, 'shipments'))->toBeFalse()
        ->and(NotificationPreferences::wantsMail($user, 'billing'))->toBeTrue()
        ->and(NotificationPreferences::wantsMail($user, 'incidents'))->toBeTrue()
        ->and(fn () => NotificationPreferences::wantsMail($user, 'desconocido'))->toThrow(InvalidArgumentException::class);
});

it('los emails de seguridad salen siempre, aunque el usuario lo haya desactivado todo', function () {
    $user = (new User)->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => false]]);

    expect((new SetPasswordNotification('tok'))->via($user))->toBe(['mail'])
        ->and((new ResetPasswordNotification('tok'))->via($user))->toBe(['mail']);
});

it('forUser: billing es null para quien no es Titular', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    inTenant($tenant, function () use ($owner, $pharmacist): void {
        expect(NotificationPreferences::forUser($owner))->toBe(['shipments' => true, 'billing' => true, 'incidents' => true])
            ->and(NotificationPreferences::forUser($pharmacist))->toBe(['shipments' => true, 'billing' => null, 'incidents' => true]);
    });
});

it('update: el Titular cambia los dos grupos; quien no lo es no cambia billing y se conserva lo guardado', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => false]])->save();

    inTenant($tenant, function () use ($owner, $pharmacist): void {
        NotificationPreferences::update($owner, ['shipments' => false, 'billing' => false]);
        NotificationPreferences::update($pharmacist, ['shipments' => false, 'billing' => true]);
    });

    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false, 'incidents' => true])
        ->and($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false, 'incidents' => true]);
});
