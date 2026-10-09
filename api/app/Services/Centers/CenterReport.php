<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Models\Center;
use App\Models\User;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterFloors;
use App\Support\Centers\CenterOptions;
use Illuminate\Support\Str;

/**
 * Datos del informe PDF del centro: los 7 pasos con etiquetas (anexo del hito 4) y, según permisos, farmacias y técnicos.
 * Solo se pintan los campos con valor: un campo oculto por su condición (null o []) no aparece.
 */
final class CenterReport
{
    public const STEP_TITLES = [
        1 => '1. Datos del Centro',
        2 => '2. Tipología',
        3 => '3. Camas y Comedores',
        4 => '4. Recursos Humanos y Equipo Interdisciplinar',
        5 => '5. Atención Médica y Prestación Farmacéutica',
        6 => '6. Recursos disponibles para el servicio de atención farmacéutica',
        7 => '7. Procedimientos relacionados con los medicamentos y el material sanitario',
    ];

    /** Etiqueta de cada columna (la de la web en el anexo, sin asterisco ni dos puntos finales). */
    public const LABELS = [
        // Paso 1
        'nombre_centro' => 'Nombre de Centro',
        'status' => 'Estado',
        'direccion' => 'Dirección',
        'ciudad' => 'Ciudad',
        'provincia' => 'Provincia',
        'zip' => 'Código Postal',
        'pais' => 'País',
        'tipos_centro' => 'Tipo de Centro',
        'gestion' => 'Gestión',
        'titularidad' => 'Titularidad',
        'plazas_autorizadas' => 'Nº Plazas autorizadas',
        'media_ocupacion' => 'Media de ocupación',
        'plazas_ocupadas' => 'Plazas ocupadas actualmente',
        'actividad_sanitaria' => 'Actividad Sanitaria',
        'deposito_medicamentos' => 'Depósito de Medicamentos',
        'servicio_farmacia' => 'Servicio de Farmacia',
        // Paso 2
        'tipologia' => 'Tipología del centro',
        'tipologia_especificar' => 'Especificar tipología',
        // Paso 3
        'numero_plantas' => 'Nº de plantas sobre planta baja',
        'camas_por_planta' => 'Nº camas por planta',
        'numero_comedores' => 'Nº de comedores',
        'ubicacion_comedores' => 'Ubicación de los comedores',
        // Paso 4
        'director' => 'Director',
        'supervisor' => 'Supervisor/Coordinador',
        'miembros_equipo_profesional' => 'Profesionales del centro',
        'cantidad_medicos' => 'Cantidad de médicos',
        'medicos' => 'Médicos',
        'cantidad_enfermeros' => 'Cantidad de enfermeros',
        'enfermeros' => 'Enfermeros',
        'cantidad_fisioterapeutas' => 'Cantidad de fisioterapeutas',
        'fisioterapeutas' => 'Fisioterapeutas',
        'cantidad_terapeutas' => 'Cantidad de terapeutas ocupacionales',
        'terapeutas' => 'Terapeutas ocupacionales',
        'cantidad_trabajadores_sociales' => 'Cantidad de trabajadores sociales',
        'trabajadores_sociales' => 'Trabajadores sociales',
        'cantidad_dietistas' => 'Cantidad de dietistas',
        'dietistas' => 'Dietistas',
        'cantidad_otros' => 'Cantidad de otros profesionales',
        'otros' => 'Otros profesionales',
        'otros_profesionales_descripcion' => 'Especificar otros profesionales',
        'miembros_equipo' => 'Miembros de equipo interdisciplinar',
        'otros_miembros' => 'Especificar otros miembros',
        'periodicidad_reuniones' => 'Periodicidad de las reuniones',
        'periodicidad_otras' => 'Especificar periodicidad',
        'dias_semana' => 'Día de la semana',
        // Paso 5
        'horario' => 'Horario del Médico',
        'sistema_informatico_recetas' => '¿El centro dispone de un sistema informático para emisión de recetas?',
        'recetas_centro_salud' => '¿Las recetas se generan por parte de los médicos del centro de salud?',
        'nombre_centro_salud' => 'Nombre del centro de salud',
        'nivel_coordinacion' => 'El nivel de coordinación de la prestación farmacéutica (obtención de recetas) con el centro de salud es',
        // Paso 6
        'tiene_espacio_farmacia' => 'El centro dispone de un espacio específico para farmacia',
        'ubicacion_farmacia' => 'Ubicación (planta)',
        'superficie_farmacia' => 'Superficie aproximada m²',
        'acceso_sanitario' => '¿El acceso está limitado al personal sanitario?',
        'senalizado' => '¿Está señalizado?',
        'nevera' => 'Nevera',
        'estanterias' => 'Estanterías suficientes para la medicación',
        'armario_estupefacientes' => 'Armario con seguridad para estupefacientes',
        'libro_estupefacientes' => 'Libro de contabilidad de estupefacientes',
        'termometro_ambiente' => 'Termómetro de temperatura ambiente',
        'termometro_nevera' => 'Termómetro de máximos y mínimos nevera',
        'mesa_preparacion' => 'Mesa para preparación de medicación',
        'ordenador' => 'Ordenador',
        'carros_medicacion' => 'Carros de medicación',
        'custodia' => '¿Dónde se custodian?',
        'sistema_distribucion' => 'Sistema de distribución de medicamentos',
        'otro_almacen' => '¿Existe otro espacio destinado para el almacén de medicación y productos sanitarios?',
        'donde_otro_almacen' => '¿Dónde?',
        // Paso 7
        'periodicidad_solicitud' => 'La solicitud de medicamentos a la oficina de farmacia se realiza con periodicidad',
        'cada_cuantos_dias' => '¿Cada cuántos días?',
        'urgencia_medicacion' => '¿La oficina de farmacia atiende la medicación de urgencia?',
        'nombre_responsable_pedidos' => 'Nombre completo de la persona responsable de la recepción de pedidos',
        'cargo_responsable_pedidos' => 'Cargo',
        'facturacion_prestacion' => 'Los medicamentos y material no incluidos en la prestación',
        'solicitud_oficina' => 'La solicitud a la oficina de farmacia',
        'especificar_solicitud' => 'Especificar otros medios',
        'entrega_medicamentos' => 'La entrega de medicamentos en el centro se realiza',
        'cuantos_dias_entrega' => '¿Cuántos días?',
        'control_medicacion' => 'Control de la medicación',
        'especificar_control_medicacion' => 'Especificar otros medios de control',
        'almacenamiento' => 'El almacenamiento se realiza en base a',
        'descripcion_almacenamiento' => 'Describir el almacenamiento',
        'distribucion_descripcion' => 'Procedimiento de distribución actual de la medicación del centro',
        'distribucion_sistema_correcto' => 'El sistema de distribución utilizado permite una correcta identificación de los medicamentos',
        'medicamentos_identificados' => 'Los medicamentos están identificados con el nombre de cada residente',
        'medicacion_prepara' => 'La medicación se prepara',
        'dias_especificar' => 'Días de preparación',
        'quien_prepara' => 'La medicación la prepara',
        'revision_medicacion' => 'Revisión de la medicación',
        'sistemas_liquidas' => '¿Existen sistemas de distribución en dosis unitarias para formas orales líquidas?',
        'admin_realiza' => 'La administración de medicamentos la realiza',
        'registro_admin' => '¿Existe un registro de la administración del tratamiento farmacológico?',
        'especificar_registro_admin' => 'Especificar tipo de registro',
        'especificar_registro_admin_valor' => 'Especificar otros tipos de registro',
        'info_registro_admin' => 'La información contenida en el registro de la administración es',
        'auto_admin' => '¿Existen pacientes responsables de la autoadministración de medicamentos?',
        'especificar_auto_admin' => 'Especificar autoadministración',
        'especificar_auto_admin_valor' => 'Especificar otra autoadministración',
        'destruccion_medicacion' => 'La medicación caducada',
        'procedimiento' => 'Procedimiento de archivo',
        'tiempo_meses' => 'Especificar el tiempo en meses',
        'doc_archivo' => 'Especificar cómo se archiva la documentación generada',
        'consentimiento' => 'Acepta la política de privacidad',
    ];

    /**
     * @return array{center: Center, sections: list<array{title: string, rows: list<array{label: string, value: string}>}>, pharmacies: list<string>|null, technicians: list<string>|null, generated_at: string}
     */
    public function data(Center $center, User $viewer): array
    {
        $sections = [];

        foreach (CenterFields::STEPS as $step => $fields) {
            $rows = [];

            foreach ($fields as $field) {
                $value = $this->format($field, $center->getAttribute($field));

                if ($value !== null) {
                    $rows[] = ['label' => self::LABELS[$field], 'value' => $value];
                }
            }

            $sections[] = ['title' => self::STEP_TITLES[$step], 'rows' => $rows];
        }

        $pharmacies = $viewer->checkPermissionTo('pharmacies.view')
            ? $center->pharmacies()->visibleTo($viewer)->orderBy('pharmacies.name')->pluck('pharmacies.name')
                ->map(fn ($name): string => (string) $name)->values()->all()
            : null;

        $technicians = $viewer->checkPermissionTo('users.view')
            ? $center->technicians()->visibleTo($viewer)->orderBy('users.name')->get()
                ->map(fn (User $user): string => trim($user->name.' '.$user->last_name))->values()->all()
            : null;

        return [
            'center' => $center,
            'sections' => $sections,
            'pharmacies' => $pharmacies,
            'technicians' => $technicians,
            'generated_at' => now()->format('d/m/Y H:i'),
        ];
    }

    public function filename(Center $center): string
    {
        $slug = Str::slug($center->nombre_centro);

        return 'informe-centro-'.($slug === '' ? 'centro' : $slug).'-'.now()->format('Y-m-d').'.pdf';
    }

    /**
     * Texto de un campo para el informe, o null si no tiene valor (no se pinta).
     */
    public function format(string $field, mixed $value): ?string
    {
        if ($value === null || $value === [] || $value === '') {
            return null;
        }

        if (in_array($field, CenterFields::BOOLEANS, true)) {
            return $value ? 'Sí' : 'No';
        }

        if (isset(CenterFields::OPTION_LISTS[$field])) {
            $list = CenterFields::OPTION_LISTS[$field];

            return implode(', ', array_map(fn ($option): string => CenterOptions::label($list, (string) $option), (array) $value));
        }

        if ($field === 'camas_por_planta' && is_array($value)) {
            $beds = [];

            foreach (CenterFloors::ordered($value) as $floor => $count) {
                $beds[] = CenterOptions::label('plantas', $floor).': '.$count;
            }

            return implode(' · ', $beds);
        }

        if ($field === 'horario' && is_array($value)) {
            $slots = [];

            foreach (CenterOptions::orderByList('dias_semana', $value) as $day => $slot) {
                $slots[] = CenterOptions::label('dias_semana', $day).': '.$slot['inicio'].'–'.$slot['fin'];
            }

            return implode(', ', $slots);
        }

        if (in_array($field, ['director', 'supervisor'], true) && is_array($value)) {
            return self::person($value);
        }

        if (in_array($field, array_column(CenterFields::PROFESSIONS, 1), true) && is_array($value)) {
            return implode('; ', array_map(self::person(...), $value));
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param  array<string, mixed>  $person
     */
    private static function person(array $person): string
    {
        $parts = array_filter(
            [$person['nombre'] ?? null, $person['telefono'] ?? null, $person['email'] ?? null],
            fn (mixed $part): bool => is_string($part) && $part !== '',
        );

        return implode(' · ', $parts);
    }
}
