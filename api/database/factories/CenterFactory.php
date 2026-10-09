<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Center;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Center>
 */
class CenterFactory extends Factory
{
    /**
     * Ficha completa y válida de los 7 pasos, ya normalizada (campos ocultos a null o []). Es el cuerpo de
     * POST /centers (añadiendo pharmacy_ids) y el fixture de la web (contrato del plan 4A).
     *
     * @return array<string, mixed>
     */
    public static function payload(): array
    {
        return [
            // Paso 1
            'nombre_centro' => 'Residencia Los Olivos',
            'status' => 'active',
            'direccion' => 'Calle Mayor, 1',
            'ciudad' => 'Valencia',
            'provincia' => 'Valencia',
            'zip' => '46001',
            'pais' => 'España',
            'tipos_centro' => ['residencia'],
            'gestion' => 'privada',
            'titularidad' => 'privada',
            'plazas_autorizadas' => 120,
            'media_ocupacion' => 100,
            'plazas_ocupadas' => 110,
            'actividad_sanitaria' => true,
            'deposito_medicamentos' => true,
            'servicio_farmacia' => false,
            // Paso 2
            'tipologia' => ['mayores_autonomos', 'mayores_diversidad_funcional'],
            'tipologia_especificar' => null,
            // Paso 3
            'numero_plantas' => 1,
            'camas_por_planta' => ['planta_baja' => 20, 'planta_1' => 25],
            'numero_comedores' => 1,
            'ubicacion_comedores' => ['planta_baja'],
            // Paso 4
            'director' => ['nombre' => 'Ana López', 'telefono' => '961000000', 'email' => 'direccion@losolivos.es'],
            'supervisor' => ['nombre' => 'Luis Pérez', 'telefono' => '961000001', 'email' => 'supervision@losolivos.es'],
            'miembros_equipo_profesional' => ['medico', 'enfermero'],
            'cantidad_medicos' => 1,
            'medicos' => [['nombre' => 'Elena Sanz', 'telefono' => '600000001', 'email' => 'sanz@losolivos.es']],
            'cantidad_enfermeros' => 2,
            'enfermeros' => [
                ['nombre' => 'Marta Gil', 'telefono' => null, 'email' => null],
                ['nombre' => 'Jorge Ruiz', 'telefono' => '600000002', 'email' => null],
            ],
            'cantidad_fisioterapeutas' => null,
            'fisioterapeutas' => [],
            'cantidad_terapeutas' => null,
            'terapeutas' => [],
            'cantidad_trabajadores_sociales' => null,
            'trabajadores_sociales' => [],
            'cantidad_dietistas' => null,
            'dietistas' => [],
            'cantidad_otros' => null,
            'otros' => [],
            'otros_profesionales_descripcion' => null,
            'miembros_equipo' => ['medico', 'farmaceutico', 'enfermero'],
            'otros_miembros' => null,
            'periodicidad_reuniones' => 'semanal',
            'periodicidad_otras' => null,
            'dias_semana' => ['lunes'],
            // Paso 5
            'horario' => [
                'lunes' => ['inicio' => '09:00', 'fin' => '14:00'],
                'miercoles' => ['inicio' => '16:00', 'fin' => '19:00'],
            ],
            'sistema_informatico_recetas' => true,
            'recetas_centro_salud' => true,
            'nombre_centro_salud' => 'Centro de Salud Ruzafa',
            'nivel_coordinacion' => 'bueno',
            // Paso 6
            'tiene_espacio_farmacia' => true,
            'ubicacion_farmacia' => ['planta_baja'],
            'superficie_farmacia' => 12,
            'acceso_sanitario' => true,
            'senalizado' => false,
            'nevera' => true,
            'estanterias' => true,
            'armario_estupefacientes' => true,
            'libro_estupefacientes' => false,
            'termometro_ambiente' => true,
            'termometro_nevera' => true,
            'mesa_preparacion' => true,
            'ordenador' => false,
            'carros_medicacion' => true,
            'custodia' => ['farmacia', 'enfermeria'],
            'sistema_distribucion' => ['blisters_sellados'],
            'otro_almacen' => false,
            'donde_otro_almacen' => null,
            // Paso 7
            'periodicidad_solicitud' => 'semanal',
            'cada_cuantos_dias' => null,
            'urgencia_medicacion' => true,
            'nombre_responsable_pedidos' => 'Carmen Vidal',
            'cargo_responsable_pedidos' => 'Supervisora de enfermería',
            'facturacion_prestacion' => 'a_los_usuarios',
            'solicitud_oficina' => 'correo_electronico',
            'especificar_solicitud' => null,
            'entrega_medicamentos' => 'semanal',
            'cuantos_dias_entrega' => null,
            'control_medicacion' => ['revisa_conforma', 'responsable_asignado'],
            'especificar_control_medicacion' => null,
            'almacenamiento' => 'paciente_alfabetico',
            'descripcion_almacenamiento' => null,
            'distribucion_descripcion' => 'Carros por planta con dosis unitarias.',
            'distribucion_sistema_correcto' => true,
            'medicamentos_identificados' => true,
            'medicacion_prepara' => 'semanal',
            'dias_especificar' => ['viernes'],
            'quien_prepara' => 'enfermeria',
            'revision_medicacion' => 'persona_distinta',
            'sistemas_liquidas' => false,
            'admin_realiza' => ['enfermeria'],
            'registro_admin' => true,
            'especificar_registro_admin' => 'paciente_toma_medicamento',
            'especificar_registro_admin_valor' => null,
            'info_registro_admin' => ['persona', 'fecha', 'hora'],
            'auto_admin' => false,
            'especificar_auto_admin' => null,
            'especificar_auto_admin_valor' => null,
            'destruccion_medicacion' => 'devuelve_farmacia',
            'procedimiento' => 'archivan_ordenes_meses',
            'tiempo_meses' => 24,
            'doc_archivo' => ['obtencion', 'administracion'],
            'consentimiento' => false,
        ];
    }

    public function definition(): array
    {
        return array_replace(self::payload(), ['nombre_centro' => 'Residencia '.fake()->lastName()]);
    }

    public function pending(): static
    {
        return $this->state(['status' => Center::STATUS_PENDING]);
    }

    public function inactive(): static
    {
        return $this->state(['status' => Center::STATUS_INACTIVE]);
    }
}
