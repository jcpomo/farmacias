<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\MissingTenantContextException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => app(TenantContext::class)->clear());

it('filtra las consultas por el cliente del contexto', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    $context = app(TenantContext::class);

    $context->runAs($a, fn () => Pharmacy::factory()->count(2)->create());
    $context->runAs($b, fn () => Pharmacy::factory()->create());

    expect($context->runAs($a, fn () => Pharmacy::query()->count()))->toBe(2)
        ->and($context->runAs($b, fn () => Pharmacy::query()->count()))->toBe(1);
});

it('asigna el tenant_id del contexto e ignora cualquier otro valor', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();

    $pharmacy = app(TenantContext::class)->runAs($a, function () use ($b) {
        $pharmacy = Pharmacy::factory()->make();
        $pharmacy->forceFill(['tenant_id' => $b->id])->save();

        return $pharmacy;
    });

    expect($pharmacy->tenant_id)->toBe($a->id);
});

it('no encuentra registros de otro cliente por ID', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    $context = app(TenantContext::class);
    $foreign = $context->runAs($b, fn () => Pharmacy::factory()->create());

    expect($context->runAs($a, fn () => Pharmacy::query()->find($foreign->id)))->toBeNull();
});

it('falla cerrado al consultar sin contexto', function () {
    expect(fn () => Pharmacy::query()->count())->toThrow(MissingTenantContextException::class);
});

it('falla cerrado al crear sin contexto', function () {
    expect(fn () => Pharmacy::factory()->create())->toThrow(MissingTenantContextException::class);
});

it('runAs restaura el contexto anterior incluso si hay excepción', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    $context = app(TenantContext::class);
    $context->set($a);

    try {
        $context->runAs($b, fn () => throw new RuntimeException('x'));
    } catch (RuntimeException) {
    }

    expect($context->id())->toBe($a->id);
});

it('normaliza el email del usuario a minúsculas sin espacios', function () {
    $user = User::factory()->create(['email' => '  Ana@Farmacia.COM ']);

    expect($user->email)->toBe('ana@farmacia.com');
});

it('inCurrentTenant limita los usuarios al cliente del contexto', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    User::factory()->for($a)->count(2)->create();
    User::factory()->for($b)->create();
    User::factory()->superadmin()->create();

    expect(app(TenantContext::class)->runAs($a, fn () => User::query()->inCurrentTenant()->count()))->toBe(2);
});

it('no permite cambiar el tenant_id de un registro existente', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    $context = app(TenantContext::class);
    $pharmacy = $context->runAs($a, fn () => Pharmacy::factory()->create());

    expect(fn () => $context->runAs($a, fn () => $pharmacy->forceFill(['tenant_id' => $b->id])->save()))
        ->toThrow(LogicException::class, 'No se puede cambiar el cliente de un registro.');

    expect(DB::table('pharmacies')->where('id', $pharmacy->id)->value('tenant_id'))->toBe($a->id);
});
