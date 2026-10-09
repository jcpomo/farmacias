<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentLocation;
use App\Models\ShipmentSignature;
use App\Models\ShipmentStatusHistory;
use App\Models\ShipmentTemperatureLog;
use App\Models\Tenant;
use App\Models\TenantSequence;
use App\Support\Shipments\ShipmentCodes;
use App\Support\Shipments\TemperatureRanges;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

function nextSequenceValue(Tenant $tenant, string $key): int
{
    return inTenant($tenant, fn (): int => DB::transaction(fn (): int => TenantSequence::next($key)));
}

function nextShipmentCode(Tenant $tenant): string
{
    return inTenant($tenant, fn (): string => DB::transaction(fn (): string => ShipmentCodes::next()));
}

it('TenantSequence::next numera por cliente y por clave, sin saltos', function () {
    $a = makeTenant();
    $b = makeTenant();

    expect(nextSequenceValue($a, 'x'))->toBe(1)
        ->and(nextSequenceValue($a, 'x'))->toBe(2)
        ->and(nextSequenceValue($a, 'y'))->toBe(1)
        ->and(nextSequenceValue($b, 'x'))->toBe(1)
        ->and(nextSequenceValue($a, 'x'))->toBe(3)
        ->and(inTenant($a, fn () => TenantSequence::query()->where('key', 'x')->sole()->tenant_id))->toBe($a->id);
});

it('si la transacción que pide el número se deshace, el número no se consume', function () {
    $tenant = makeTenant();

    try {
        inTenant($tenant, fn () => DB::transaction(function (): void {
            TenantSequence::next('x');

            throw new RuntimeException('falla el alta');
        }));
    } catch (RuntimeException) {
    }

    expect(nextSequenceValue($tenant, 'x'))->toBe(1);
});

it('el código es ALB-{año}-{0000} con el año de Madrid y crece a 5 cifras pasado 9999', function () {
    $tenant = makeTenant();

    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    expect(nextShipmentCode($tenant))->toBe('ALB-2026-0001')
        ->and(nextShipmentCode($tenant))->toBe('ALB-2026-0002');

    // 23:30 UTC del 31 de diciembre ya es 1 de enero en Madrid: empieza la serie de 2027.
    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));
    expect(nextShipmentCode($tenant))->toBe('ALB-2027-0001');

    inTenant($tenant, fn () => TenantSequence::query()->where('key', 'shipments.2027')->update(['value' => 9999]));
    expect(nextShipmentCode($tenant))->toBe('ALB-2027-10000');
});

it('todas las tablas de albaranes llevan tenant_id autorrellenado y fallan cerradas sin cliente', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy]);
    $shipment = makeShipment($tenant, $pharmacy, $center);

    inTenant($tenant, function () use ($shipment, $tenant): void {
        $item = $shipment->items()->create(['name' => 'Omeprazol 20mg', 'quantity' => 2, 'position' => 0]);
        $log = $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => now(), 'is_out_of_range' => false]);
        $history = ShipmentStatusHistory::record($shipment, null, Shipment::STATUS_DRAFT, null, null);
        $location = $shipment->locations()->create(['lat' => 39.47, 'lng' => -0.37, 'recorded_at' => now()]);

        foreach ([$shipment, $item, $log, $history, $location] as $model) {
            expect($model->tenant_id)->toBe($tenant->id);
        }

        expect($shipment->fresh()?->status)->toBe(Shipment::STATUS_DRAFT)
            ->and($log->fresh()?->source)->toBe(ShipmentTemperatureLog::SOURCE_MANUAL)
            ->and($item->fresh()?->is_returned)->toBeFalse()
            ->and($history->changed_at)->not->toBeNull();
    });

    expect(fn () => Shipment::query()->count())->toThrow(MissingTenantContextException::class)
        ->and(fn () => ShipmentItem::query()->count())->toThrow(MissingTenantContextException::class)
        ->and(fn () => TenantSequence::query()->count())->toThrow(MissingTenantContextException::class);
});

it('tenant_id, el estado y el código nunca se asignan en bloque', function () {
    foreach ([Shipment::class, ShipmentItem::class, ShipmentTemperatureLog::class, ShipmentSignature::class, ShipmentStatusHistory::class, ShipmentLocation::class, TenantSequence::class] as $class) {
        expect((new $class)->getFillable())->not->toContain('tenant_id');
    }

    expect((new Shipment)->getFillable())->not->toContain('status')->not->toContain('code')->not->toContain('uuid')
        ->and((new ShipmentItem)->getFillable())->not->toContain('is_returned');
});

it('los rangos de temperatura salen de la configuración y sus extremos están dentro', function () {
    expect(TemperatureRanges::all())->toBe(['room' => ['min' => 15, 'max' => 25], 'cold_chain' => ['min' => 2, 'max' => 8]])
        ->and(TemperatureRanges::isOutOfRange('room', 25.0))->toBeFalse()
        ->and(TemperatureRanges::isOutOfRange('room', 25.01))->toBeTrue()
        ->and(TemperatureRanges::isOutOfRange('room', 14.99))->toBeTrue()
        ->and(TemperatureRanges::isOutOfRange('cold_chain', 2.0))->toBeFalse()
        ->and(TemperatureRanges::isOutOfRange('cold_chain', 8.5))->toBeTrue()
        ->and(TemperatureRanges::describe('room'))->toBe('15–25 °C')
        ->and(TemperatureRanges::describe('cold_chain'))->toBe('2–8 °C');

    config(['gesfar.shipments.temperature_ranges.room' => ['min' => 10, 'max' => 30.5]]);

    expect(TemperatureRanges::isOutOfRange('room', 27.5))->toBeFalse()
        ->and(TemperatureRanges::describe('room'))->toBe('10–30,5 °C');
});
