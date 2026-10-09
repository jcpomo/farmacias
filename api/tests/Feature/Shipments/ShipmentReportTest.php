<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\ShipmentEvidence;
use App\Services\Shipments\ShipmentReport;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * «Farmacias Ruzafa»: ALB-2026-0007 entregado por Ana Ruiz desde «Farmacia Norte» a «Residencia Los Olivos», con dos
 * líneas (una devuelta), dos lecturas (una fuera de rango), firma y observaciones.
 *
 * @return array{tenant: Tenant, owner: User, viewer: User, pharmacistB: User, shipment: Shipment}
 */
function shipmentReportScenario(): array
{
    $tenant = makeTenant(['name' => 'Farmacias Ruzafa']);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $viewer = makeTenantUser($tenant, ['shipments.view']);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver->pharmacies()->attach($a->id);
    $viewer->pharmacies()->attach($a->id);
    $pharmacistB->pharmacies()->attach($b->id);
    $center = makeCenter($tenant, [$a], [
        'nombre_centro' => 'Residencia Los Olivos', 'direccion' => 'C/ Mayor 1', 'zip' => '41001', 'ciudad' => 'Sevilla', 'provincia' => 'Sevilla',
    ]);
    $shipment = makeShipment($tenant, $a, $center, [
        'code' => 'ALB-2026-0007', 'status' => Shipment::STATUS_DELIVERED, 'driver_id' => $driver->id,
        'scheduled_at' => '2026-07-01 06:00:00', 'departed_at' => '2026-07-01 06:30:00',
        'arrived_at' => '2026-07-01 08:00:00', 'completed_at' => '2026-07-01 08:00:00',
        'num_packages' => 3, 'has_room_cooler' => true, 'room_cooler_serial' => 'R-9', 'notes' => 'Entregar en recepción',
    ]);

    inTenant($tenant, function () use ($shipment, $driver): void {
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1', 'expiry_date' => '2027-01-31']);
        $returned = $shipment->items()->create(['position' => 1, 'name' => 'Insulina', 'quantity' => 1, 'requires_cold_chain' => true]);
        $returned->forceFill(['is_returned' => true, 'return_reason' => 'Caja dañada'])->save();
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 27.5, 'recorded_at' => '2026-07-01 06:30:00', 'is_out_of_range' => true]);
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => '2026-07-01 08:00:00', 'is_out_of_range' => false]);
        app(ShipmentEvidence::class)->storeSignature($shipment, base64_decode(SIGNATURE_PNG_BASE64), 'María López', '12345678Z', Carbon::parse('2026-07-01 08:00:00', 'UTC'), $driver);
    });

    return compact('tenant', 'owner', 'viewer', 'pharmacistB', 'shipment');
}

function shipmentReportHtml(Tenant $tenant, Shipment $shipment): string
{
    return inTenant($tenant, fn () => view('reports.shipment', app(ShipmentReport::class)->data($shipment))->render());
}

it('descarga el PDF con el nombre Albaran_{code}.pdf, también desde la papelera', function () {
    $s = shipmentReportScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->get("/api/shipments/{$s['shipment']->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('Albaran_ALB-2026-0007.pdf')
        ->and(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue();

    inTenant($s['tenant'], fn () => $s['shipment']->delete());
    $this->get("/api/shipments/{$s['shipment']->id}/pdf")->assertOk();
});

it('exige shipments.download_pdf y ver el albarán; aislado entre clientes', function () {
    $s = shipmentReportScenario();

    Sanctum::actingAs($s['viewer']);
    $this->getJson("/api/shipments/{$s['shipment']->id}/pdf")->assertForbidden();
    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/shipments/{$s['shipment']->id}/pdf")->assertNotFound();

    assertTenantIsolation($this, shipmentReportScenario()['owner'], $s['shipment']->id, ['show' => '/api/shipments/{id}/pdf']);
});

it('pinta cabecera, origen, destino, tiempos en Madrid, carga, líneas, temperaturas, firma y observaciones', function () {
    $this->travelTo(Carbon::parse('2026-07-01 10:30:00', 'UTC'));
    $s = shipmentReportScenario();

    expect(shipmentReportHtml($s['tenant'], $s['shipment']))
        ->toContain('<p class="meta">Farmacias Ruzafa</p>')
        ->toContain('<h1>Albarán ALB-2026-0007</h1>')
        ->toContain('Estado: Entregado · Tipo: Residencia · Generado el 01/07/2026 12:30')
        ->toContain('<tr><th>Farmacia</th><td>Farmacia Norte</td></tr>')
        ->toContain('<tr><th>Conductor</th><td>Ana Ruiz</td></tr>')
        ->toContain('<tr><th>Centro</th><td>Residencia Los Olivos</td></tr>')
        ->toContain('<tr><th>Dirección</th><td>C/ Mayor 1, 41001 Sevilla, Sevilla</td></tr>')
        ->toContain('<tr><th>Programado</th><td>01/07/2026 08:00</td></tr>')
        ->toContain('<tr><th>Salida</th><td>01/07/2026 08:30</td></tr>')
        ->toContain('<tr><th>Llegada</th><td>01/07/2026 10:00</td></tr>')
        ->toContain('<tr><th>Bultos</th><td>3</td></tr>')
        ->toContain('<td>Omeprazol 20mg</td><td>123456</td><td>2</td><td>L1</td><td>31/01/2027</td><td>No</td><td></td>')
        ->toContain('<td>Insulina</td><td></td><td>1</td><td></td><td></td><td>Sí</td><td>Devuelta: Caja dañada</td>')
        ->toContain('<tr><th>Nevera de ambiente</th><td>Nº de serie: R-9 · Rango: 15–25 °C</td></tr>')
        ->toContain('<td class="out">27,50 °C (fuera de rango: 15–25 °C)</td>')
        ->toContain('<td class="">20,00 °C</td>')
        ->toContain('src="data:image/png;base64,'.SIGNATURE_PNG_BASE64.'"')
        ->toContain('<tr><th>Recibido por</th><td>María López</td></tr>')
        ->toContain('<tr><th>DNI</th><td>12345678Z</td></tr>')
        ->toContain('<tr><th>Fecha</th><td>01/07/2026 10:00</td></tr>')
        ->toContain('<h2>Observaciones</h2>')
        ->toContain('Entregar en recepción')
        ->not->toContain('Motivo de');
});

it('pinta el motivo de la cancelación, el fallo o la devolución', function () {
    $s = shipmentReportScenario();
    inTenant($s['tenant'], function () use ($s): void {
        $s['shipment']->forceFill(['status' => Shipment::STATUS_CANCELLED])->save();
        ShipmentStatusHistory::record($s['shipment'], Shipment::STATUS_PENDING, Shipment::STATUS_CANCELLED, $s['owner'], 'Centro cerrado por obras');
    });

    expect(shipmentReportHtml($s['tenant'], $s['shipment']))
        ->toContain('Estado: Cancelado')
        ->toContain('<h2>Motivo de la cancelación</h2>')
        ->toContain('<p>Centro cerrado por obras</p>');
});
