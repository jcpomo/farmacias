<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

it('ejecuta el job dentro del cliente indicado y restaura el contexto anterior', function () {
    $tenant = makeTenant();
    $seen = [];

    (new SetTenantContext($tenant->id))->handle(new stdClass, function () use (&$seen): void {
        $seen = [app(TenantContext::class)->id(), getPermissionsTeamId()];
    });

    expect($seen)->toBe([$tenant->id, $tenant->id])
        ->and(app(TenantContext::class)->has())->toBeFalse()
        ->and(getPermissionsTeamId())->toBeNull();
});

it('olvida los roles cargados sin cliente de los usuarios del job', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    // Así quedan las relaciones cuando el job se deserializa sin team de Spatie.
    $user->setRelation('roles', new EloquentCollection)->setRelation('permissions', new EloquentCollection);
    $job = new class($user)
    {
        public function __construct(public User $user) {}
    };

    $isOwner = null;
    (new SetTenantContext($tenant->id))->handle($job, function (object $job) use (&$isOwner): void {
        $isOwner = $job->user->hasRole(BaseRole::OWNER);
    });

    expect($isOwner)->toBeTrue();
});

it('también olvida las relaciones de los usuarios dentro de colecciones (notificaciones en cola)', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    $user->setRelation('roles', new EloquentCollection);
    $job = new class(new EloquentCollection([$user]))
    {
        public function __construct(public EloquentCollection $notifiables) {}
    };

    $loaded = null;
    (new SetTenantContext($tenant->id))->handle($job, function (object $job) use (&$loaded): void {
        $loaded = $job->notifiables->first()->relationLoaded('roles');
    });

    expect($loaded)->toBeFalse();
});

it('descarta el job si el cliente ya no existe', function () {
    $ran = false;

    (new SetTenantContext(999999))->handle(new stdClass, function () use (&$ran): void {
        $ran = true;
    });

    expect($ran)->toBeFalse();
});

it('la invitación de un usuario de cliente se ejecuta con su cliente', function () {
    $tenant = makeTenant();
    $middleware = (new SetPasswordNotification('token'))->middleware(makeTenantUser($tenant), 'mail');

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(SetTenantContext::class)
        ->and($middleware[0]->tenantId)->toBe($tenant->id)
        ->and((new SetPasswordNotification('token'))->middleware(User::factory()->superadmin()->create(), 'mail'))->toBe([]);
});
