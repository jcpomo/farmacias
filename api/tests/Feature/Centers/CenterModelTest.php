<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterFloors;
use App\Support\Centers\CenterOptions;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;

it('guarda la ficha completa de la factoría con sus tipos', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy], ['nombre_centro' => 'Residencia Los Olivos']);

    $fresh = inTenant($tenant, fn () => Center::query()->findOrFail($center->id));

    expect($fresh->tenant_id)->toBe($tenant->id)
        ->and($fresh->status)->toBe(Center::STATUS_ACTIVE)
        ->and($fresh->actividad_sanitaria)->toBeTrue()
        ->and($fresh->servicio_farmacia)->toBeFalse()
        ->and($fresh->plazas_autorizadas)->toBe(120)
        ->and($fresh->tipos_centro)->toBe(['residencia'])
        ->and($fresh->camas_por_planta)->toEqual(['planta_baja' => 20, 'planta_1' => 25])
        ->and($fresh->consentimiento)->toBeFalse()
        ->and($fresh->latitude)->toBeNull()
        ->and(Arr::only($fresh->attributesToArray(), CenterFields::COLUMNS))->toEqual(CenterFactory::payload());
});

it('cada columna del anexo existe en la tabla, además de las de ubicación, consentimiento y autoría', function () {
    expect(CenterFields::COLUMNS)->toHaveCount(103)
        ->and(array_unique(CenterFields::COLUMNS))->toHaveCount(103)
        ->and(Schema::hasColumns('centers', [
            ...CenterFields::COLUMNS, 'tenant_id', 'latitude', 'longitude', 'consent_at', 'center_invitation_id', 'created_by', 'deleted_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('center_pharmacy', ['center_id', 'pharmacy_id']))->toBeTrue()
        ->and(Schema::hasColumns('center_user', ['center_id', 'user_id']))->toBeTrue();
});

it('el catálogo de opciones tiene las 29 listas del anexo y cada campo de opción apunta a una lista', function () {
    expect(array_keys(config('gesfar.center_options')))->toHaveCount(29)
        ->and(CenterOptions::forApi()['estados_centro'])->toBe([
            ['value' => 'active', 'label' => 'Activo'],
            ['value' => 'pending', 'label' => 'Pendiente'],
            ['value' => 'inactive', 'label' => 'Inactivo'],
        ])
        ->and(CenterOptions::values('plantas'))->toHaveCount(11)
        ->and(CenterOptions::label('tipos_centro', 'centro_dia'))->toBe('Centro de Día')
        ->and(CenterOptions::label('tipos_centro', 'desconocido'))->toBe('desconocido');

    foreach (CenterFields::OPTION_LISTS as $field => $list) {
        expect(in_array($field, CenterFields::COLUMNS, true))->toBeTrue("{$field} no es una columna")
            ->and(CenterOptions::values($list))->not->toBeEmpty();
    }
});

it('calcula las plantas válidas de un centro y las ordena', function () {
    expect(CenterFloors::valid(0))->toBe(['planta_baja'])
        ->and(CenterFloors::valid('2'))->toBe(['planta_baja', 'planta_1', 'planta_2'])
        ->and(CenterFloors::valid(null))->toBe(['planta_baja'])
        ->and(CenterFloors::valid(15))->toHaveCount(11)
        ->and(CenterFloors::sameFloors(['planta_1', 'planta_baja'], ['planta_baja', 'planta_1']))->toBeTrue()
        ->and(CenterFloors::sameFloors(['planta_baja'], ['planta_baja', 'planta_1']))->toBeFalse()
        ->and(array_keys(CenterFloors::ordered(['planta_1' => 3, 'planta_baja' => 2])))->toBe(['planta_baja', 'planta_1']);
});

it('relaciona centros con farmacias y técnicos en los dos sentidos', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $center = makeCenter($tenant, [$pharmacy]);
    $center->technicians()->attach($technician->id);

    inTenant($tenant, function () use ($center, $pharmacy, $technician): void {
        expect($center->pharmacies()->pluck('pharmacies.id')->all())->toEqual([$pharmacy->id])
            ->and($center->technicians()->pluck('users.id')->all())->toEqual([$technician->id])
            ->and($pharmacy->centers()->pluck('centers.id')->all())->toEqual([$center->id])
            ->and($technician->centers()->pluck('centers.id')->all())->toEqual([$center->id]);
    });
});

it('el borrado es lógico y aísla por cliente', function () {
    $tenant = makeTenant();
    $center = makeCenter($tenant);
    $other = makeCenter(makeTenant());

    inTenant($tenant, function () use ($center, $other): void {
        $center->delete();

        expect(Center::query()->count())->toBe(0)
            ->and(Center::withTrashed()->findOrFail($center->id)->trashed())->toBeTrue()
            ->and(Center::withTrashed()->find($other->id))->toBeNull();
    });
});
