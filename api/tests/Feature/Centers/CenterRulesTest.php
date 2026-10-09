<?php

declare(strict_types=1);

use App\Http\Requests\Centers\CenterRules;
use App\Models\Pharmacy;
use App\Rules\VisibleTo;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Claves con error al validar el alta con la ficha de la factoría cambiada por $overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return list<string>
 */
function centerRuleErrors(array $overrides): array
{
    $data = array_replace(CenterFactory::payload(), $overrides);

    return Validator::make($data, CenterRules::forCreate($data))->errors()->keys();
}

/**
 * Columnas normalizadas del alta (lanza ValidationException si no es válida).
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function normalizedCenter(array $data): array
{
    return CenterRules::normalizeAll(Validator::make($data, CenterRules::forCreate($data))->validate());
}

it('la ficha de la factoría es válida y se normaliza sin cambios', function () {
    expect(centerRuleErrors([]))->toBe([])
        ->and(normalizedCenter(CenterFactory::payload()))->toEqual(CenterFactory::payload());
});

it('rechaza lo que el anexo marca como obligatorio o fuera de rango', function (array $overrides, array $errors) {
    expect(centerRuleErrors($overrides))->toBe($errors);
})->with([
    'obligatorios de varios pasos' => [['nombre_centro' => 'A', 'zip' => '46', 'nombre_responsable_pedidos' => null], ['nombre_centro', 'zip', 'nombre_responsable_pedidos']],
    '1. tipología «otros» sin especificar' => [['tipologia' => ['otros']], ['tipologia_especificar']],
    '2. camas sin una planta' => [['numero_plantas' => 2], ['camas_por_planta']],
    '2. camas con una planta de más' => [['camas_por_planta' => ['planta_baja' => 1, 'planta_1' => 1, 'planta_2' => 1]], ['camas_por_planta']],
    '2. más de 10 plantas' => [['numero_plantas' => 11], ['numero_plantas', 'camas_por_planta']],
    '2. comedor en una planta que no existe' => [['ubicacion_comedores' => ['planta_2']], ['ubicacion_comedores.0']],
    '2. farmacia en una planta que no existe' => [['ubicacion_farmacia' => ['planta_3']], ['ubicacion_farmacia.0']],
    '3. comedores sin ubicación' => [['numero_comedores' => 2, 'ubicacion_comedores' => []], ['ubicacion_comedores']],
    '4. filas distintas de la cantidad' => [['cantidad_medicos' => 2], ['medicos']],
    '4. fila sin nombre' => [['medicos' => [['nombre' => '', 'telefono' => null, 'email' => null]]], ['medicos.0.nombre']],
    '4. cantidad por encima de 100' => [['miembros_equipo_profesional' => ['medico'], 'cantidad_medicos' => 101, 'medicos' => []], ['cantidad_medicos', 'medicos']],
    '4. email de fila no válido' => [['enfermeros' => [['nombre' => 'Marta', 'telefono' => null, 'email' => 'no-es-email'], ['nombre' => 'Jorge', 'telefono' => null, 'email' => null]]], ['enfermeros.0.email']],
    'director sin teléfono' => [['director' => ['nombre' => 'Ana', 'telefono' => '', 'email' => 'ana@centro.es']], ['director.telefono']],
    'director con email no válido' => [['director' => ['nombre' => 'Ana', 'telefono' => '960000000', 'email' => 'ana']], ['director.email']],
    '7. día de reunión no laborable' => [['dias_semana' => ['sabado']], ['dias_semana.0']],
    'horario vacío' => [['horario' => []], ['horario']],
    'horario con fin anterior al inicio' => [['horario' => ['lunes' => ['inicio' => '14:00', 'fin' => '09:00']]], ['horario.lunes.fin']],
    'horario con fin igual al inicio' => [['horario' => ['lunes' => ['inicio' => '09:00', 'fin' => '09:00']]], ['horario.lunes.fin']],
    'horario con un día que no existe' => [['horario' => ['festivo' => ['inicio' => '09:00', 'fin' => '10:00']]], ['horario']],
    'hora con formato no válido' => [['horario' => ['lunes' => ['inicio' => '9:00', 'fin' => '14:00']]], ['horario.lunes.inicio']],
    '8. recetas del centro de salud sin su nombre' => [['nombre_centro_salud' => null], ['nombre_centro_salud']],
    '9. espacio de farmacia sin ubicación ni respuestas' => [['ubicacion_farmacia' => [], 'acceso_sanitario' => null, 'senalizado' => null], ['ubicacion_farmacia', 'acceso_sanitario', 'senalizado']],
    '11. cada cuántos días obligatorio' => [['periodicidad_solicitud' => 'cada_cierta_cantidad_dias'], ['cada_cuantos_dias']],
    '11. cada cuántos días fuera de rango' => [['periodicidad_solicitud' => 'cada_cierta_cantidad_dias', 'cada_cuantos_dias' => 366], ['cada_cuantos_dias']],
    '13. días de entrega fuera de rango' => [['entrega_medicamentos' => 'varios_dias_semana', 'cuantos_dias_entrega' => 8], ['cuantos_dias_entrega']],
    '14. otros medios de control sin especificar' => [['control_medicacion' => ['otros_medios']], ['especificar_control_medicacion']],
    '16. preparación semanal sin días' => [['dias_especificar' => []], ['dias_especificar']],
    '19. autoadministración sin especificar' => [['auto_admin' => true], ['especificar_auto_admin']],
    '21. meses de archivo fuera de rango' => [['tiempo_meses' => 601], ['tiempo_meses']],
    'estado fuera de catálogo' => [['status' => 'borrador'], ['status']],
    'tipo de centro fuera de catálogo' => [['tipos_centro' => ['hospital']], ['tipos_centro.0']],
    'gestión fuera de catálogo' => [['gestion' => 'mixta'], ['gestion']],
    'opciones repetidas' => [['tipologia' => ['mayores_autonomos', 'mayores_autonomos']], ['tipologia.0', 'tipologia.1']],
    'lista que no es lista' => [['custodia' => 'farmacia'], ['custodia']],
    'nivel de coordinación fuera de catálogo' => [['nivel_coordinacion' => 'excelente'], ['nivel_coordinacion']],
    'tipo de registro fuera de catálogo' => [['especificar_registro_admin' => 'diario'], ['especificar_registro_admin']],
    'sí/no que no es booleano' => [['actividad_sanitaria' => 'si'], ['actividad_sanitaria']],
    'documentación de archivo vacía' => [['doc_archivo' => []], ['doc_archivo']],
]);

it('guarda null o [] en los campos que oculta una condición, aunque lleguen con valor', function (array $overrides, array $expected) {
    expect(normalizedCenter(array_replace(CenterFactory::payload(), $overrides)))->toMatchArray($expected);
})->with([
    '1. tipología sin «otros»' => [['tipologia_especificar' => 'Algo'], ['tipologia_especificar' => null]],
    '1. tipología con «otros»' => [['tipologia' => ['otros'], 'tipologia_especificar' => 'Personas sin hogar'], ['tipologia_especificar' => 'Personas sin hogar']],
    '3. sin comedores' => [['numero_comedores' => 0, 'ubicacion_comedores' => ['planta_baja']], ['ubicacion_comedores' => []]],
    '4. profesión no marcada' => [
        ['miembros_equipo_profesional' => ['enfermero'], 'cantidad_medicos' => 3, 'medicos' => [['nombre' => 'X']]],
        ['cantidad_medicos' => null, 'medicos' => [], 'cantidad_enfermeros' => 2],
    ],
    '4. cantidad omitida cuenta como 0' => [
        ['miembros_equipo_profesional' => ['dietista']],
        ['cantidad_dietistas' => 0, 'dietistas' => [], 'cantidad_medicos' => null, 'medicos' => [], 'cantidad_enfermeros' => null, 'enfermeros' => []],
    ],
    '5. descripción de otros profesionales sin «otros»' => [['otros_profesionales_descripcion' => 'Podólogo'], ['otros_profesionales_descripcion' => null]],
    '6. otros miembros sin «otros»' => [['otros_miembros' => 'Capellán'], ['otros_miembros' => null]],
    '7. periodicidad semanal' => [['periodicidad_otras' => 'Bimestral'], ['periodicidad_otras' => null, 'dias_semana' => ['lunes']]],
    '7. periodicidad «otras»' => [
        ['periodicidad_reuniones' => 'otras', 'periodicidad_otras' => 'Bimestral', 'dias_semana' => ['lunes']],
        ['periodicidad_otras' => 'Bimestral', 'dias_semana' => []],
    ],
    '8. recetas sin centro de salud' => [['recetas_centro_salud' => false, 'nombre_centro_salud' => 'CS Ruzafa'], ['nombre_centro_salud' => null]],
    '9. sin espacio de farmacia' => [
        ['tiene_espacio_farmacia' => false],
        ['ubicacion_farmacia' => [], 'superficie_farmacia' => null, 'acceso_sanitario' => null, 'senalizado' => null, 'nevera' => true],
    ],
    '10. sin otro almacén' => [['donde_otro_almacen' => 'Sótano'], ['donde_otro_almacen' => null]],
    '11. periodicidad semanal' => [['cada_cuantos_dias' => 5], ['cada_cuantos_dias' => null]],
    '11. cada cierta cantidad de días' => [['periodicidad_solicitud' => 'cada_cierta_cantidad_dias', 'cada_cuantos_dias' => 15], ['cada_cuantos_dias' => 15]],
    '12. solicitud por correo' => [['especificar_solicitud' => 'Fax'], ['especificar_solicitud' => null]],
    '13. entrega semanal' => [['cuantos_dias_entrega' => 3], ['cuantos_dias_entrega' => null]],
    '14. control sin otros medios' => [['especificar_control_medicacion' => 'Auditoría'], ['especificar_control_medicacion' => null]],
    '15. almacenamiento por paciente' => [['descripcion_almacenamiento' => 'Por planta'], ['descripcion_almacenamiento' => null]],
    '16. preparación diaria' => [['medicacion_prepara' => 'diaria', 'dias_especificar' => ['lunes']], ['dias_especificar' => []]],
    '17. sin registro de administración' => [
        ['registro_admin' => false, 'especificar_registro_admin_valor' => 'X'],
        ['especificar_registro_admin' => null, 'info_registro_admin' => [], 'especificar_registro_admin_valor' => null],
    ],
    '18. registro que no es «otros»' => [['especificar_registro_admin_valor' => 'Hoja propia'], ['especificar_registro_admin_valor' => null]],
    '19. sin autoadministración' => [['especificar_auto_admin' => 'registro'], ['especificar_auto_admin' => null]],
    '20. autoadministración que no es «otro»' => [
        ['auto_admin' => true, 'especificar_auto_admin' => 'registro', 'especificar_auto_admin_valor' => 'X'],
        ['especificar_auto_admin' => 'registro', 'especificar_auto_admin_valor' => null],
    ],
    '21. sin archivo por meses' => [['procedimiento' => 'no_se_archivan'], ['tiempo_meses' => null]],
]);

it('normaliza tipos y el orden de plantas y días', function () {
    $normalized = normalizedCenter(array_replace(CenterFactory::payload(), [
        'actividad_sanitaria' => '1',
        'plazas_autorizadas' => '120',
        'camas_por_planta' => ['planta_1' => '25', 'planta_baja' => 20],
        'horario' => ['miercoles' => ['inicio' => '16:00', 'fin' => '19:00'], 'lunes' => ['inicio' => '09:00', 'fin' => '14:00']],
        'enfermeros' => [['nombre' => 'Marta Gil'], ['nombre' => 'Jorge Ruiz', 'telefono' => '600000002']],
    ]));

    expect($normalized['actividad_sanitaria'])->toBeTrue()
        ->and($normalized['plazas_autorizadas'])->toBe(120)
        ->and($normalized['camas_por_planta'])->toBe(['planta_baja' => 20, 'planta_1' => 25])
        ->and(array_keys($normalized['horario']))->toBe(['lunes', 'miercoles'])
        ->and($normalized['enfermeros'])->toBe([
            ['nombre' => 'Marta Gil', 'telefono' => null, 'email' => null],
            ['nombre' => 'Jorge Ruiz', 'telefono' => '600000002', 'email' => null],
        ]);
});

it('22. el consentimiento es opcional en el asistente interno y sin enviarlo no se toca', function () {
    expect(normalizedCenter(Arr::except(CenterFactory::payload(), 'consentimiento')))->not->toHaveKey('consentimiento')
        ->and(normalizedCenter(array_replace(CenterFactory::payload(), ['consentimiento' => true]))['consentimiento'])->toBeTrue();
});

it('las reglas de un paso suelto solo validan sus campos y usan lo guardado de los demás pasos', function () {
    $tenant = makeTenant();
    $center = makeCenter($tenant, attributes: ['numero_plantas' => 2, 'camas_por_planta' => ['planta_baja' => 1, 'planta_1' => 1, 'planta_2' => 1]]);
    $step6 = Arr::only(array_replace(CenterFactory::payload(), ['ubicacion_farmacia' => ['planta_2'], 'numero_plantas' => 0]), CenterRules::step(6)->fields());

    $errors = Validator::make($step6, CenterRules::forStep(6, $center, $step6))->errors()->keys();

    expect($errors)->toBe([])
        ->and(array_keys(CenterRules::forStep(2, $center, [])))->toBe(['tipologia', 'tipologia.*', 'tipologia_especificar'])
        ->and(CenterRules::effectiveData(6, $center, ['numero_plantas' => 0, 'nevera' => false]))->toMatchArray(['numero_plantas' => 2, 'nevera' => false]);
});

it('VisibleTo acepta solo ids que ve el usuario', function () {
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);

    $errors = inTenant($tenant, fn () => Validator::make(
        ['ids' => [$a->id, (string) $a->id, $b->id, 'x']],
        ['ids.*' => [new VisibleTo(Pharmacy::class, $pharmacist)]],
    )->errors()->keys());

    expect($errors)->toBe(['ids.2', 'ids.3']);
});
