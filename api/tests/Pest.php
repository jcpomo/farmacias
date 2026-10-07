<?php

declare(strict_types=1);

use App\Contracts\BillingGateway;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\TenantRoleProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBillingGateway;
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
