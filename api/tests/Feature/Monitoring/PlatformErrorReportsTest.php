<?php

declare(strict_types=1);

use App\Models\ErrorReport;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Carbon\CarbonInterface;
use Laravel\Sanctum\Sanctum;

/**
 * Error ya registrado (el modelo solo admite `resolved_at` en asignación masiva).
 *
 * @param  array<string, mixed>  $attributes
 */
function errorReportRow(array $attributes = []): ErrorReport
{
    $seen = $attributes['last_seen_at'] ?? now();

    $report = new ErrorReport;
    $report->forceFill(array_merge([
        'fingerprint' => sha1((string) random_int(0, PHP_INT_MAX)),
        'source' => ErrorReport::SOURCE_API,
        'exception_class' => RuntimeException::class,
        'message' => 'Fallo de prueba',
        'file' => 'app/Services/Foo.php',
        'line' => 42,
        'trace' => '#0 app/Http/Controllers/FooController.php:10 App\\Services\\Foo->bar()',
        'last_context' => ['method' => 'GET', 'path' => '/api/foo', 'route' => 'api/foo', 'tenant_id' => 7, 'user_id' => 9, 'release' => 'abc1234', 'user_agent' => 'Chrome 120 / Windows'],
        'occurrences' => 3,
        'occurrences_since_alert' => 1,
        'first_seen_at' => $seen instanceof CarbonInterface ? $seen->copy()->subDay() : $seen,
        'last_seen_at' => $seen,
        'resolved_at' => null,
        'last_alerted_at' => $seen,
    ], $attributes))->save();

    return $report;
}

function actingAsSuperadmin(): User
{
    $admin = User::factory()->superadmin()->create();
    Sanctum::actingAs($admin);

    return $admin;
}

it('lista los errores paginados, del más reciente al más antiguo', function () {
    actingAsSuperadmin();
    $old = errorReportRow(['message' => 'Antiguo', 'last_seen_at' => now()->subDays(2)]);
    $new = errorReportRow(['message' => 'Reciente', 'last_seen_at' => now()->subMinute()]);
    $middle = errorReportRow(['message' => 'Medio', 'last_seen_at' => now()->subHour(), 'resolved_at' => now()]);

    $response = $this->getJson('/api/platform/error-reports?per_page=2')->assertOk();

    expect($response->json('data.*.id'))->toBe([$new->id, $middle->id])
        ->and($response->json('meta'))->toBe(['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2]);
    $response->assertJsonPath('data.0', [
        'id' => $new->id,
        'source' => 'api',
        'exception_class' => RuntimeException::class,
        'message' => 'Reciente',
        'file' => 'app/Services/Foo.php',
        'line' => 42,
        'occurrences' => 3,
        'status' => 'open',
        'first_seen_at' => $new->first_seen_at->toIso8601String(),
        'last_seen_at' => $new->last_seen_at->toIso8601String(),
        'resolved_at' => null,
    ]);
    $response->assertJsonPath('data.1.status', 'resolved');
    expect($response->json('data.0'))->not->toHaveKey('trace');

    $this->getJson('/api/platform/error-reports?page=2&per_page=2')->assertOk()->assertJsonPath('data.0.id', $old->id);
});

it('filtra por estado y origen y busca por mensaje o clase', function () {
    actingAsSuperadmin();
    $open = errorReportRow(['message' => 'Abierto en la API']);
    $resolved = errorReportRow(['message' => 'Resuelto', 'resolved_at' => now()]);
    $web = errorReportRow(['source' => 'web-browser', 'exception_class' => 'Error', 'message' => 'TypeError en el navegador']);
    $server = errorReportRow(['source' => 'web-server', 'exception_class' => 'Error', 'message' => 'Fallo en Next']);
    $query = errorReportRow(['exception_class' => 'Illuminate\\Database\\QueryException', 'message' => 'SQLSTATE[HY000]']);

    $ids = fn (string $url): array => collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

    expect($ids('/api/platform/error-reports?filter[status]=open'))->toBe(collect([$open->id, $web->id, $server->id, $query->id])->sort()->values()->all())
        ->and($ids('/api/platform/error-reports?filter[status]=resolved'))->toBe([$resolved->id])
        ->and($ids('/api/platform/error-reports?filter[source]=web-browser'))->toBe([$web->id])
        ->and($ids('/api/platform/error-reports?filter[source]=web-server&filter[status]=open'))->toBe([$server->id])
        ->and($ids('/api/platform/error-reports?search=navegador'))->toBe([$web->id])
        ->and($ids('/api/platform/error-reports?search=QueryException'))->toBe([$query->id]);
});

it('rechaza un estado o un origen desconocidos', function (string $query, string $field) {
    actingAsSuperadmin();

    $this->getJson('/api/platform/error-reports?'.$query)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    ['filter[status]=todos', 'filter.status'],
    ['filter[source]=otro', 'filter.source'],
]);

it('no falla con parámetros de listado en forma de array y escapa los comodines', function () {
    actingAsSuperadmin();
    errorReportRow(['message' => 'Cien por cien']);
    $percent = errorReportRow(['message' => 'Al 100% del disco']);

    $this->getJson('/api/platform/error-reports?sort[]=x&search[]=y&filter[status][]=z&filter[source][]=w')->assertOk();
    $this->getJson('/api/platform/error-reports?search=%25')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $percent->id);
});

it('ordena por veces o primera vez si se pide', function () {
    actingAsSuperadmin();
    $few = errorReportRow(['occurrences' => 1]);
    $many = errorReportRow(['occurrences' => 50]);

    expect($this->getJson('/api/platform/error-reports?sort=-occurrences')->json('data.*.id'))->toBe([$many->id, $few->id])
        ->and($this->getJson('/api/platform/error-reports?sort=occurrences')->json('data.*.id'))->toBe([$few->id, $many->id]);
});

it('muestra el detalle con el contexto y la pila', function () {
    actingAsSuperadmin();
    $report = errorReportRow();

    $this->getJson("/api/platform/error-reports/{$report->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $report->id)
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.trace', $report->trace)
        ->assertJsonPath('data.context', $report->last_context)
        ->assertJsonPath('data.occurrences_since_alert', 1)
        ->assertJsonPath('data.last_alerted_at', $report->last_alerted_at->toIso8601String());

    $this->getJson('/api/platform/error-reports/999999')->assertNotFound();
});

it('marca un error como resuelto y lo reabre', function () {
    actingAsSuperadmin();
    $report = errorReportRow(['occurrences' => 5]);

    $this->travelTo(now()->startOfMinute());
    $this->patchJson("/api/platform/error-reports/{$report->id}", ['resolved' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'resolved')
        ->assertJsonPath('data.resolved_at', now()->toIso8601String());
    expect($report->fresh()->resolved_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($report->fresh()->occurrences)->toBe(5);

    // Resolver otra vez no cambia la fecha.
    $this->travel(5)->minutes();
    $this->patchJson("/api/platform/error-reports/{$report->id}", ['resolved' => true])
        ->assertOk()
        ->assertJsonPath('data.resolved_at', now()->subMinutes(5)->toIso8601String());

    $this->patchJson("/api/platform/error-reports/{$report->id}", ['resolved' => false])
        ->assertOk()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.resolved_at', null);
    expect($report->fresh()->resolved_at)->toBeNull();
});

it('exige resolved booleano', function (array $body) {
    actingAsSuperadmin();
    $report = errorReportRow();

    $this->patchJson("/api/platform/error-reports/{$report->id}", $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['resolved']);
})->with([
    'vacío' => [[]],
    'nulo' => [['resolved' => null]],
    'texto' => [['resolved' => 'quizá']],
]);

it('un usuario de cliente no accede a los errores de la plataforma', function () {
    $report = errorReportRow();
    Sanctum::actingAs(makeTenantUser(makeTenant(), role: BaseRole::OWNER));

    $this->getJson('/api/platform/error-reports')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    $this->getJson("/api/platform/error-reports/{$report->id}")->assertForbidden();
    $this->patchJson("/api/platform/error-reports/{$report->id}", ['resolved' => true])->assertForbidden();

    expect($report->fresh()->resolved_at)->toBeNull();
});

it('sin sesión responde 401', function () {
    $report = errorReportRow();

    $this->getJson('/api/platform/error-reports')->assertUnauthorized();
    $this->getJson("/api/platform/error-reports/{$report->id}")->assertUnauthorized();
    $this->patchJson("/api/platform/error-reports/{$report->id}", ['resolved' => true])->assertUnauthorized();
});
