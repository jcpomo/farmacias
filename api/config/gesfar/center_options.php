<?php

declare(strict_types=1);

/*
 * Listas de opciones de la ficha del centro: slug => etiqueta. Fuente: anexo del hito 4
 * (docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md). Si cambia algo, se cambia primero allí.
 * La validación usa los slugs (Rule::in) y el informe PDF y la web pintan las etiquetas.
 */
return [
    'estados_centro' => [
        'active' => 'Activo',
        'pending' => 'Pendiente',
        'inactive' => 'Inactivo',
    ],
    'tipos_centro' => [
        'residencia' => 'Residencia',
        'centro_dia' => 'Centro de Día',
        'centro_sociosanitario' => 'Centro Sociosanitario',
    ],
    'publica_privada' => [
        'publica' => 'Pública',
        'privada' => 'Privada',
    ],
    'tipologias' => [
        'mayores_autonomos' => 'Personas mayores autónomas',
        'mayores_diversidad_funcional' => 'Personas mayores con diversidad funcional',
        'dano_cerebral_adquirido' => 'Personas con daño cerebral adquirido',
        'menores_65_diversidad_funcional' => 'Personas menores de 65 con diversidad funcional intelectual o DCA',
        'otros' => 'Otros',
    ],
    'plantas' => [
        'planta_baja' => 'Planta Baja',
        'planta_1' => 'Planta 1',
        'planta_2' => 'Planta 2',
        'planta_3' => 'Planta 3',
        'planta_4' => 'Planta 4',
        'planta_5' => 'Planta 5',
        'planta_6' => 'Planta 6',
        'planta_7' => 'Planta 7',
        'planta_8' => 'Planta 8',
        'planta_9' => 'Planta 9',
        'planta_10' => 'Planta 10',
    ],
    'profesiones_centro' => [
        'medico' => 'Médico',
        'enfermero' => 'Enfermero',
        'fisioterapeuta' => 'Fisioterapeuta',
        'terapeuta_ocupacional' => 'Terapeuta Ocupacional',
        'trabajador_social' => 'Trabajador/a Social',
        'dietista' => 'Dietista',
        'otros' => 'Otros',
    ],
    'miembros_equipo_interdisciplinar' => [
        'medico' => 'Médico',
        'farmaceutico' => 'Farmacéutico',
        'enfermero' => 'Enfermero',
        'psicologo' => 'Psicólogo',
        'trabajador_social' => 'Trabajador social',
        'dietista' => 'Dietista',
        'auxiliar_enfermeria' => 'Auxiliar de enfermería',
        'fisioterapeuta' => 'Fisioterapeuta',
        'otros' => 'Otros',
    ],
    'periodicidades_reunion' => [
        'semanal' => 'Semanal',
        'quincenal' => 'Quincenal',
        'mensual' => 'Mensual',
        'otras' => 'Otras',
    ],
    'dias_laborables' => [
        'lunes' => 'Lunes',
        'martes' => 'Martes',
        'miercoles' => 'Miércoles',
        'jueves' => 'Jueves',
        'viernes' => 'Viernes',
    ],
    'dias_semana' => [
        'lunes' => 'Lunes',
        'martes' => 'Martes',
        'miercoles' => 'Miércoles',
        'jueves' => 'Jueves',
        'viernes' => 'Viernes',
        'sabado' => 'Sábado',
        'domingo' => 'Domingo',
    ],
    'niveles_coordinacion' => [
        'muy_bueno' => 'Muy Bueno',
        'bueno' => 'Bueno',
        'regular' => 'Regular',
        'malo' => 'Malo',
    ],
    'lugares_custodia' => [
        'farmacia' => 'Farmacia',
        'enfermeria' => 'Enfermería',
        'comedor' => 'Comedor',
        'en_planta' => 'En planta',
        'otros' => 'Otros',
    ],
    'sistemas_distribucion' => [
        'dosis_unitarias_24h' => 'Dosis Unitarias c/24 horas',
        'dosis_unitarias_semanal' => 'Dosis Unitarias semanal',
        'blisters_sellados' => 'Blisters de medicación sellados (sistema Venalink)',
        'estuches' => 'Estuches de medicación',
        'bandejas' => 'Bandejas de medicación',
    ],
    'periodicidades_solicitud' => [
        'varias_veces_dia' => 'Varias veces al día',
        'diaria' => 'Diaria',
        'semanal' => 'Semanal',
        'cada_cierta_cantidad_dias' => 'Cada cierta cantidad de días',
    ],
    'facturaciones_prestacion' => [
        'al_centro' => 'Se facturan como tal al centro',
        'a_los_usuarios' => 'Se facturan como tal a los usuarios',
    ],
    'medios_solicitud' => [
        'telefono' => 'Se realiza por teléfono',
        'correo_electronico' => 'Correo electrónico',
        'sistema_informatico' => 'Sistema informático',
        'otros_medios' => 'Otros medios',
    ],
    'frecuencias_entrega' => [
        'varias_veces_dia' => 'Varias veces al día',
        'diaria' => 'Diaria',
        'semanal' => 'Semanal',
        'varios_dias_semana' => 'Varios días a la semana',
    ],
    'controles_medicacion' => [
        'revisa_conforma' => 'El centro revisa y conforma la medicación recibida',
        'responsable_asignado' => 'Existe un responsable asignado a la función de revisión y validación de la medicación recibida',
        'registra_incidencias' => 'Se registran por escrito las incidencias en el proceso de obtención de medicamentos',
        'sistema_archivo' => 'Existe un sistema de archivo de pedidos emitidos y recibidos con la oficina de farmacia',
        'otros_medios' => 'Otros medios',
    ],
    'criterios_almacenamiento' => [
        'especialidades_alfabetico' => 'Especialidades farmacéuticas, orden alfabético',
        'paciente_alfabetico' => 'Paciente, por orden alfabético y especialidades farmacéuticas (cajas individuales por paciente)',
        'otro' => 'Otro',
    ],
    'frecuencias_preparacion' => [
        'varias_veces_dia' => 'Varias veces al día',
        'diaria' => 'Diaria',
        'semanal' => 'Semanal',
        'varias_veces_semana' => 'Varias veces a la semana',
    ],
    'preparadores_medicacion' => [
        'enfermeria' => 'Enfermería',
        'auxiliar_enfermeria' => 'Auxiliar de enfermería',
        'tecnico_farmacia' => 'Técnico en farmacia',
    ],
    'revisiones_medicacion' => [
        'persona_distinta' => 'La medicación se revisa previamente a la distribución por una persona distinta a la que la prepara',
        'misma_persona' => 'La medicación se revisa previamente a la distribución por la misma persona que la prepara',
        'no_se_revisa' => 'No se revisa la medicación preparada',
    ],
    'administradores_medicacion' => [
        'enfermeria' => 'Enfermería',
        'auxiliar_enfermeria' => 'Auxiliar de enfermería',
    ],
    'tipos_registro_admin' => [
        'paciente_toma_medicamento' => 'El registro es por paciente, toma y medicamento',
        'paciente_toma' => 'El registro es por paciente y toma',
        'general_por_toma' => 'El registro es general por toma',
        'otros' => 'Otros',
    ],
    'info_registro_admin' => [
        'persona' => 'Persona que la ha realizado',
        'fecha' => 'Fecha',
        'hora' => 'Hora de la administración',
        'dosis_no_administradas' => 'Dosis no administradas',
        'dosis_no_administradas_causa' => 'Dosis no administradas especificando causa o razón',
    ],
    'tipos_auto_admin' => [
        'registro' => 'Existe un registro de pacientes en esta situación',
        'dispositivo' => 'La medicación se prepara en algún dispositivo especial de dosis unitarias',
        'orden' => 'El médico indica en la orden esta situación',
        'otro' => 'Otro',
    ],
    'destinos_caducada' => [
        'devuelve_farmacia' => 'Se devuelve a la oficina de farmacia',
        'tira_directamente' => 'Se tira directamente',
        'procedimientos_destruccion' => 'Existen procedimientos para la destrucción de medicamentos caducados',
        'empresa_especializada' => 'El centro tiene contratada con empresa especializada la recogida de residuos sanitarios y medicación caducada',
    ],
    'procedimientos_archivo' => [
        'no_se_archivan' => 'No se archivan los registros generados en los procedimientos en relación al medicamento',
        'archivan_ordenes_meses' => 'Se archivan las órdenes médicas durante cierta cantidad de meses',
        'archiva_documentacion' => 'Se archiva la documentación generada en los procedimientos de:',
    ],
    'documentacion_archivo' => [
        'obtencion' => 'Obtención (hojas de pedido, incidencias, ...)',
        'almacenamiento' => 'Almacenamiento (gestión de stocks)',
        'distribucion' => 'Distribución (hojas de elaboración de dosis unitarias, hojas de revisión)',
        'administracion' => 'Administración (hojas de registro de la administración)',
    ],
];
