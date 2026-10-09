<?php

declare(strict_types=1);

namespace App\Support\Centers;

/**
 * Columnas de la ficha del centro por paso del asistente y su tipo (anexo del hito 4). Es la única lista de columnas en
 * código: el modelo, las reglas, el Resource y el informe salen de aquí.
 */
final class CenterFields
{
    public const STEP_1 = [
        'nombre_centro', 'status', 'direccion', 'ciudad', 'provincia', 'zip', 'pais', 'tipos_centro', 'gestion', 'titularidad',
        'plazas_autorizadas', 'media_ocupacion', 'plazas_ocupadas', 'actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia',
    ];

    public const STEP_2 = ['tipologia', 'tipologia_especificar'];

    public const STEP_3 = ['numero_plantas', 'camas_por_planta', 'numero_comedores', 'ubicacion_comedores'];

    public const STEP_4 = [
        'director', 'supervisor', 'miembros_equipo_profesional',
        'cantidad_medicos', 'medicos', 'cantidad_enfermeros', 'enfermeros', 'cantidad_fisioterapeutas', 'fisioterapeutas',
        'cantidad_terapeutas', 'terapeutas', 'cantidad_trabajadores_sociales', 'trabajadores_sociales',
        'cantidad_dietistas', 'dietistas', 'cantidad_otros', 'otros', 'otros_profesionales_descripcion',
        'miembros_equipo', 'otros_miembros', 'periodicidad_reuniones', 'periodicidad_otras', 'dias_semana',
    ];

    public const STEP_5 = ['horario', 'sistema_informatico_recetas', 'recetas_centro_salud', 'nombre_centro_salud', 'nivel_coordinacion'];

    public const STEP_6 = [
        'tiene_espacio_farmacia', 'ubicacion_farmacia', 'superficie_farmacia', 'acceso_sanitario', 'senalizado',
        'nevera', 'estanterias', 'armario_estupefacientes', 'libro_estupefacientes', 'termometro_ambiente', 'termometro_nevera',
        'mesa_preparacion', 'ordenador', 'carros_medicacion', 'custodia', 'sistema_distribucion', 'otro_almacen', 'donde_otro_almacen',
    ];

    public const STEP_7 = [
        'periodicidad_solicitud', 'cada_cuantos_dias', 'urgencia_medicacion', 'nombre_responsable_pedidos', 'cargo_responsable_pedidos',
        'facturacion_prestacion', 'solicitud_oficina', 'especificar_solicitud', 'entrega_medicamentos', 'cuantos_dias_entrega',
        'control_medicacion', 'especificar_control_medicacion', 'almacenamiento', 'descripcion_almacenamiento',
        'distribucion_descripcion', 'distribucion_sistema_correcto', 'medicamentos_identificados', 'medicacion_prepara',
        'dias_especificar', 'quien_prepara', 'revision_medicacion', 'sistemas_liquidas', 'admin_realiza', 'registro_admin',
        'especificar_registro_admin', 'especificar_registro_admin_valor', 'info_registro_admin', 'auto_admin',
        'especificar_auto_admin', 'especificar_auto_admin_valor', 'destruccion_medicacion', 'procedimiento', 'tiempo_meses',
        'doc_archivo', 'consentimiento',
    ];

    public const STEPS = [
        1 => self::STEP_1, 2 => self::STEP_2, 3 => self::STEP_3, 4 => self::STEP_4,
        5 => self::STEP_5, 6 => self::STEP_6, 7 => self::STEP_7,
    ];

    public const COLUMNS = [
        ...self::STEP_1, ...self::STEP_2, ...self::STEP_3, ...self::STEP_4, ...self::STEP_5, ...self::STEP_6, ...self::STEP_7,
    ];

    /** Sí/No: boolean nullable (null = sin responder u oculto). */
    public const BOOLEANS = [
        'actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia', 'sistema_informatico_recetas', 'recetas_centro_salud',
        'tiene_espacio_farmacia', 'acceso_sanitario', 'senalizado', 'nevera', 'estanterias', 'armario_estupefacientes',
        'libro_estupefacientes', 'termometro_ambiente', 'termometro_nevera', 'mesa_preparacion', 'ordenador', 'carros_medicacion',
        'otro_almacen', 'urgencia_medicacion', 'distribucion_sistema_correcto', 'medicamentos_identificados', 'sistemas_liquidas',
        'registro_admin', 'auto_admin', 'consentimiento',
    ];

    public const INTEGERS = [
        'plazas_autorizadas', 'media_ocupacion', 'plazas_ocupadas', 'numero_plantas', 'numero_comedores',
        'cantidad_medicos', 'cantidad_enfermeros', 'cantidad_fisioterapeutas', 'cantidad_terapeutas',
        'cantidad_trabajadores_sociales', 'cantidad_dietistas', 'cantidad_otros', 'superficie_farmacia',
        'cada_cuantos_dias', 'cuantos_dias_entrega', 'tiempo_meses',
    ];

    /** Listas (elección múltiple y filas de profesionales): se guardan [] cuando no aplican. */
    public const LISTS = [
        'tipos_centro', 'tipologia', 'ubicacion_comedores', 'miembros_equipo_profesional',
        'medicos', 'enfermeros', 'fisioterapeutas', 'terapeutas', 'trabajadores_sociales', 'dietistas', 'otros',
        'miembros_equipo', 'dias_semana', 'ubicacion_farmacia', 'custodia', 'sistema_distribucion', 'control_medicacion',
        'dias_especificar', 'admin_realiza', 'info_registro_admin', 'doc_archivo',
    ];

    /** Objetos JSON: {nombre, telefono, email}, {planta: camas} y {dia: {inicio, fin}}. */
    public const OBJECTS = ['camas_por_planta', 'director', 'supervisor', 'horario'];

    /** Campo de opción (único o múltiple) → lista de config/gesfar/center_options.php. */
    public const OPTION_LISTS = [
        'status' => 'estados_centro',
        'tipos_centro' => 'tipos_centro',
        'gestion' => 'publica_privada',
        'titularidad' => 'publica_privada',
        'tipologia' => 'tipologias',
        'ubicacion_comedores' => 'plantas',
        'miembros_equipo_profesional' => 'profesiones_centro',
        'miembros_equipo' => 'miembros_equipo_interdisciplinar',
        'periodicidad_reuniones' => 'periodicidades_reunion',
        'dias_semana' => 'dias_laborables',
        'nivel_coordinacion' => 'niveles_coordinacion',
        'ubicacion_farmacia' => 'plantas',
        'custodia' => 'lugares_custodia',
        'sistema_distribucion' => 'sistemas_distribucion',
        'periodicidad_solicitud' => 'periodicidades_solicitud',
        'facturacion_prestacion' => 'facturaciones_prestacion',
        'solicitud_oficina' => 'medios_solicitud',
        'entrega_medicamentos' => 'frecuencias_entrega',
        'control_medicacion' => 'controles_medicacion',
        'almacenamiento' => 'criterios_almacenamiento',
        'medicacion_prepara' => 'frecuencias_preparacion',
        'dias_especificar' => 'dias_semana',
        'quien_prepara' => 'preparadores_medicacion',
        'revision_medicacion' => 'revisiones_medicacion',
        'admin_realiza' => 'administradores_medicacion',
        'especificar_registro_admin' => 'tipos_registro_admin',
        'info_registro_admin' => 'info_registro_admin',
        'especificar_auto_admin' => 'tipos_auto_admin',
        'destruccion_medicacion' => 'destinos_caducada',
        'procedimiento' => 'procedimientos_archivo',
        'doc_archivo' => 'documentacion_archivo',
    ];

    /** Profesión de miembros_equipo_profesional → [columna de cantidad, columna de filas]. */
    public const PROFESSIONS = [
        'medico' => ['cantidad_medicos', 'medicos'],
        'enfermero' => ['cantidad_enfermeros', 'enfermeros'],
        'fisioterapeuta' => ['cantidad_fisioterapeutas', 'fisioterapeutas'],
        'terapeuta_ocupacional' => ['cantidad_terapeutas', 'terapeutas'],
        'trabajador_social' => ['cantidad_trabajadores_sociales', 'trabajadores_sociales'],
        'dietista' => ['cantidad_dietistas', 'dietistas'],
        'otros' => ['cantidad_otros', 'otros'],
    ];
}
