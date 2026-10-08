<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', 'tenant'])->prefix('api/_iso')->group(function () {
        Route::get('/safe', fn () => response()->json(['data' => Pharmacy::query()->get(['id'])]));
        Route::get('/safe/{pharmacy}', fn (Pharmacy $pharmacy) => response()->json(['data' => ['id' => $pharmacy->id]]));
        Route::put('/safe/{pharmacy}', fn (Pharmacy $pharmacy) => response()->json(['data' => ['id' => $pharmacy->id]]));
        Route::delete('/safe/{pharmacy}', fn (Pharmacy $pharmacy) => response()->noContent());
        Route::post('/safe/{pharmacy}/touch', fn (Pharmacy $pharmacy) => response()->json(['data' => ['id' => $pharmacy->id]]));
        Route::post('/link', fn (Request $request) => response()->json(['data' => $request->validate(['pharmacy_id' => ['required', new TenantExists(Pharmacy::class)]])]));
        Route::get('/leaky', fn () => response()->json(['data' => Pharmacy::query()->withoutGlobalScopes()->get(['id'])]));
        Route::get('/leaky/{id}', fn (string $id) => response()->json(['data' => Pharmacy::query()->withoutGlobalScopes()->findOrFail($id)->only('id')]));
        Route::post('/leaky-link', fn (Request $request) => response()->json(['data' => $request->validate(['pharmacy_id' => ['required', 'exists:pharmacies,id']])]));
    });
});

/**
 * @return array{0: Pharmacy, 1: User}
 */
function isolationHelperScenario(): array
{
    $victim = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());
    $tenant = makeTenant();
    inTenant($tenant, fn () => Pharmacy::factory()->create());

    return [$victim, makeTenantUser($tenant, role: BaseRole::OWNER)];
}

it('pasa cuando las rutas respetan el aislamiento', function () {
    [$victim, $intruder] = isolationHelperScenario();

    $routes = [
        'list' => '/api/_iso/safe',
        'show' => '/api/_iso/safe/{id}',
        'update' => ['/api/_iso/safe/{id}', ['name' => 'X']],
        'delete' => '/api/_iso/safe/{id}',
        'post' => ['/api/_iso/safe/{id}/touch'],
        'link' => [['POST', '/api/_iso/link', ['pharmacy_id' => $victim->id], 'pharmacy_id']],
    ];

    expect(fn () => assertTenantIsolation($this, $intruder, $victim->id, $routes))->not->toThrow(Throwable::class);
});

it('falla si la ficha de otro cliente es accesible', function () {
    [$victim, $intruder] = isolationHelperScenario();

    expect(fn () => assertTenantIsolation($this, $intruder, $victim->id, ['show' => '/api/_iso/leaky/{id}']))
        ->toThrow(AssertionFailedError::class);
});

it('falla si el listado incluye recursos de otro cliente', function () {
    [$victim, $intruder] = isolationHelperScenario();

    expect(fn () => assertTenantIsolation($this, $intruder, $victim->id, ['list' => '/api/_iso/leaky']))
        ->toThrow(AssertionFailedError::class);
});

it('falla si se puede enlazar un recurso de otro cliente', function () {
    [$victim, $intruder] = isolationHelperScenario();

    expect(fn () => assertTenantIsolation($this, $intruder, $victim->id, [
        'link' => [['POST', '/api/_iso/leaky-link', ['pharmacy_id' => $victim->id], 'pharmacy_id']],
    ]))->toThrow(AssertionFailedError::class);
});
