<?php

declare(strict_types=1);

use App\Models\Role;
use App\Support\Permissions\BaseRole;

it('no permite crear un rol sin cliente', function () {
    expect(fn () => Role::create(['name' => 'X', 'guard_name' => 'web']))
        ->toThrow(LogicException::class, 'Un rol debe pertenecer a un cliente');
});

it('no permite dejar un rol existente sin cliente', function () {
    $tenant = makeTenant();
    $role = Role::query()->where('team_id', $tenant->id)->where('name', BaseRole::DRIVER)->firstOrFail();

    expect(fn () => $role->update(['team_id' => null]))
        ->toThrow(LogicException::class, 'Un rol debe pertenecer a un cliente');
});
