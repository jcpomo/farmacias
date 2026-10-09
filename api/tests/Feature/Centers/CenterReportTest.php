<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Centers\CenterReport;
use App\Support\Centers\CenterFields;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * «Residencia Los Olivos» (atendida por A) con el técnico Tomás asignado. Un usuario de A con solo centers.view y un
 * farmacéutico de B.
 *
 * @return array{tenant: Tenant, owner: User, technician: User, viewer: User, pharmacistB: User, center: Center}
 */
function centerReportScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Tomás', 'last_name' => 'Técnico']);
    $viewer = makeTenantUser($tenant, ['centers.view']);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician->pharmacies()->attach($a->id);
    $viewer->pharmacies()->attach($a->id);
    $pharmacistB->pharmacies()->attach($b->id);
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);
    $center->technicians()->attach($technician->id);

    return compact('tenant', 'owner', 'technician', 'viewer', 'pharmacistB', 'center');
}

function centerReportHtml(Tenant $tenant, Center $center, User $viewer): string
{
    return inTenant($tenant, fn () => view('reports.center', app(CenterReport::class)->data($center, $viewer))->render());
}

it('descarga el informe en PDF con su nombre de archivo', function () {
    $s = centerReportScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->get("/api/centers/{$s['center']->id}/report")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->headers->get('Content-Disposition'))->toContain('informe-centro-residencia-los-olivos-'.now()->format('Y-m-d').'.pdf')
        ->and(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue();
});

it('expone Content-Disposition por CORS para que la web lea el nombre del archivo', function () {
    config(['cors.allowed_origins' => ['https://app.gesfar.es']]);
    $s = centerReportScenario();
    Sanctum::actingAs($s['owner']);

    $this->withHeaders(['Origin' => 'https://app.gesfar.es'])->get("/api/centers/{$s['center']->id}/report")->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://app.gesfar.es')
        ->assertHeader('Access-Control-Expose-Headers', 'Content-Disposition');
});

it('exige centers.download_report y ver el centro', function () {
    $s = centerReportScenario();

    Sanctum::actingAs($s['viewer']);
    $this->getJson("/api/centers/{$s['center']->id}/report")->assertForbidden();
    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/centers/{$s['center']->id}/report")->assertNotFound();

    assertTenantIsolation($this, centerReportScenario()['owner'], $s['center']->id, ['show' => '/api/centers/{id}/report']);
});

it('pinta los 7 pasos con sus etiquetas, las opciones por su nombre y los sí/no reales', function () {
    $s = centerReportScenario();

    expect(centerReportHtml($s['tenant'], $s['center'], $s['owner']))
        ->toContain('<h2>1. Datos del Centro</h2>')
        ->toContain('<h2>7. Procedimientos relacionados con los medicamentos y el material sanitario</h2>')
        ->toContain('<tr><th>Estado</th><td>Activo</td></tr>')
        ->toContain('<tr><th>Depósito de Medicamentos</th><td>Sí</td></tr>')
        ->toContain('<tr><th>Servicio de Farmacia</th><td>No</td></tr>')
        ->toContain('<tr><th>¿Está señalizado?</th><td>No</td></tr>')
        ->toContain('<tr><th>Tipo de Centro</th><td>Residencia</td></tr>')
        ->toContain('<tr><th>Tipología del centro</th><td>Personas mayores autónomas, Personas mayores con diversidad funcional</td></tr>')
        ->toContain('<tr><th>Nº camas por planta</th><td>Planta Baja: 20 · Planta 1: 25</td></tr>')
        ->toContain('<tr><th>Ubicación (planta)</th><td>Planta Baja</td></tr>')
        ->toContain('<tr><th>Horario del Médico</th><td>Lunes: 09:00–14:00, Miércoles: 16:00–19:00</td></tr>')
        ->toContain('<tr><th>Director</th><td>Ana López · 961000000 · direccion@losolivos.es</td></tr>')
        ->toContain('<tr><th>Enfermeros</th><td>Marta Gil; Jorge Ruiz · 600000002</td></tr>')
        ->toContain('<tr><th>Especificar el tiempo en meses</th><td>24</td></tr>')
        ->not->toContain('<th>¿Cada cuántos días?</th>')
        ->not->toContain('<th>Especificar otros medios</th>');
});

it('pinta los técnicos solo a quien puede ver usuarios; las farmacias visibles, a todos', function () {
    $s = centerReportScenario();

    expect(centerReportHtml($s['tenant'], $s['center'], $s['owner']))
        ->toContain('<h2>Farmacias que atienden al centro</h2>')
        ->toContain('Farmacia A')
        ->toContain('<h2>Técnicos asignados</h2>')
        ->toContain('Tomás Técnico')
        ->and(centerReportHtml($s['tenant'], $s['center'], $s['technician']))
        ->toContain('Farmacias que atienden al centro')
        ->not->toContain('Técnicos asignados');
});

it('tiene una etiqueta para cada columna de la ficha', function () {
    expect(array_keys(CenterReport::LABELS))->toEqualCanonicalizing(CenterFields::COLUMNS)
        ->and(array_keys(CenterReport::STEP_TITLES))->toBe(array_keys(CenterFields::STEPS));
});

it('el informe lista las farmacias sin exigir pharmacies.view, pero los técnicos sí exigen users.view', function () {
    $s = centerReportScenario();
    $html = centerReportHtml($s['tenant'], $s['center'], $s['viewer']);

    expect($html)->toContain('Farmacia A')->not->toContain('Tomás Técnico');
    expect(centerReportHtml($s['tenant'], $s['center'], $s['owner']))->toContain('Farmacia A')->toContain('Tomás Técnico');
});

it('muestra la hora de generación en la zona horaria de Madrid, no en UTC', function () {
    $this->travelTo(Carbon::parse('2026-07-01 10:30:00', 'UTC'));
    $s = centerReportScenario();

    expect(centerReportHtml($s['tenant'], $s['center'], $s['owner']))->toContain('Informe generado el 01/07/2026 12:30');

    $this->travelTo(Carbon::parse('2026-01-15 10:30:00', 'UTC'));

    expect(centerReportHtml($s['tenant'], $s['center'], $s['owner']))->toContain('Informe generado el 15/01/2026 11:30');
});
