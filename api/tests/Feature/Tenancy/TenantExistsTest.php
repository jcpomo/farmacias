<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Support\Facades\Validator;

it('acepta ids del cliente actual y rechaza los de otro cliente', function () {
    $a = makeTenant();
    $b = makeTenant();
    $own = inTenant($a, fn () => Pharmacy::factory()->create());
    $foreign = inTenant($b, fn () => Pharmacy::factory()->create());

    $errors = inTenant($a, fn () => Validator::make(
        ['ids' => [$own->id, (string) $own->id, $foreign->id]],
        ['ids.*' => [new TenantExists(Pharmacy::class)]],
    )->errors()->keys());

    expect($errors)->toBe(['ids.2']);
});

it('también filtra por cliente los modelos sin scope global, como User', function () {
    $a = makeTenant();
    $own = makeTenantUser($a);
    $foreign = makeTenantUser(makeTenant());

    $errors = inTenant($a, fn () => Validator::make(
        ['ids' => [$own->id, $foreign->id]],
        ['ids.*' => [new TenantExists(User::class)]],
    )->errors()->keys());

    expect($errors)->toBe(['ids.1']);
});

it('rechaza registros borrados y valores que no son ids', function () {
    $a = makeTenant();
    $deleted = inTenant($a, function () {
        $pharmacy = Pharmacy::factory()->create();
        $pharmacy->delete();

        return $pharmacy;
    });

    $errors = inTenant($a, fn () => Validator::make(
        ['ids' => [$deleted->id, 'abc', ['x'], '1 OR 1=1']],
        ['ids.*' => [new TenantExists(Pharmacy::class)]],
    )->errors()->keys());
    sort($errors);

    expect($errors)->toBe(['ids.0', 'ids.1', 'ids.2', 'ids.3']);
});

it('usa el mensaje de validación en español', function () {
    $message = inTenant(makeTenant(), fn () => Validator::make(
        ['pharmacy_id' => 999999],
        ['pharmacy_id' => [new TenantExists(Pharmacy::class)]],
    )->errors()->first('pharmacy_id'));

    expect($message)->toContain('no existe');
});

it('sin cliente en el contexto falla cerrado', function () {
    $pharmacy = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());

    expect(fn () => Validator::make(['id' => $pharmacy->id], ['id' => [new TenantExists(Pharmacy::class)]])->passes())
        ->toThrow(MissingTenantContextException::class);
});
