<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centros (anexo del hito 4: docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md). Todas las columnas son
 * nullable salvo nombre_centro, status y consentimiento: lo obligatorio lo impone la validación, porque los campos ocultos
 * por una condición se guardan como null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('centers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();

            // Paso 1: Datos del Centro
            $table->string('nombre_centro');
            $table->string('status', 20)->default('active');
            $table->string('direccion')->nullable();
            $table->string('ciudad')->nullable();
            $table->string('provincia')->nullable();
            $table->string('zip', 10)->nullable();
            $table->string('pais')->nullable();
            $table->json('tipos_centro')->nullable();
            $table->string('gestion', 20)->nullable();
            $table->string('titularidad', 20)->nullable();
            $table->unsignedSmallInteger('plazas_autorizadas')->nullable();
            $table->unsignedSmallInteger('media_ocupacion')->nullable();
            $table->unsignedSmallInteger('plazas_ocupadas')->nullable();
            $table->boolean('actividad_sanitaria')->nullable();
            $table->boolean('deposito_medicamentos')->nullable();
            $table->boolean('servicio_farmacia')->nullable();

            // Paso 2: Tipología
            $table->json('tipologia')->nullable();
            $table->string('tipologia_especificar')->nullable();

            // Paso 3: Camas y Comedores
            $table->unsignedSmallInteger('numero_plantas')->nullable();
            $table->json('camas_por_planta')->nullable();
            $table->unsignedSmallInteger('numero_comedores')->nullable();
            $table->json('ubicacion_comedores')->nullable();

            // Paso 4: Equipo
            $table->json('director')->nullable();
            $table->json('supervisor')->nullable();
            $table->json('miembros_equipo_profesional')->nullable();
            foreach ([
                'cantidad_medicos' => 'medicos',
                'cantidad_enfermeros' => 'enfermeros',
                'cantidad_fisioterapeutas' => 'fisioterapeutas',
                'cantidad_terapeutas' => 'terapeutas',
                'cantidad_trabajadores_sociales' => 'trabajadores_sociales',
                'cantidad_dietistas' => 'dietistas',
                'cantidad_otros' => 'otros',
            ] as $count => $rows) {
                $table->unsignedSmallInteger($count)->nullable();
                $table->json($rows)->nullable();
            }
            $table->text('otros_profesionales_descripcion')->nullable();
            $table->json('miembros_equipo')->nullable();
            $table->text('otros_miembros')->nullable();
            $table->string('periodicidad_reuniones', 20)->nullable();
            $table->string('periodicidad_otras')->nullable();
            $table->json('dias_semana')->nullable();

            // Paso 5: Atención Médica
            $table->json('horario')->nullable();
            $table->boolean('sistema_informatico_recetas')->nullable();
            $table->boolean('recetas_centro_salud')->nullable();
            $table->string('nombre_centro_salud')->nullable();
            $table->string('nivel_coordinacion', 20)->nullable();

            // Paso 6: Farmacia (las farmacias que atienden el centro van en center_pharmacy)
            $table->boolean('tiene_espacio_farmacia')->nullable();
            $table->json('ubicacion_farmacia')->nullable();
            $table->unsignedSmallInteger('superficie_farmacia')->nullable();
            $table->boolean('acceso_sanitario')->nullable();
            $table->boolean('senalizado')->nullable();
            foreach (['nevera', 'estanterias', 'armario_estupefacientes', 'libro_estupefacientes', 'termometro_ambiente',
                'termometro_nevera', 'mesa_preparacion', 'ordenador', 'carros_medicacion'] as $equipment) {
                $table->boolean($equipment)->nullable();
            }
            $table->json('custodia')->nullable();
            $table->json('sistema_distribucion')->nullable();
            $table->boolean('otro_almacen')->nullable();
            $table->string('donde_otro_almacen')->nullable();

            // Paso 7: Procedimientos
            $table->string('periodicidad_solicitud', 40)->nullable();
            $table->unsignedSmallInteger('cada_cuantos_dias')->nullable();
            $table->boolean('urgencia_medicacion')->nullable();
            $table->string('nombre_responsable_pedidos')->nullable();
            $table->string('cargo_responsable_pedidos')->nullable();
            $table->string('facturacion_prestacion', 40)->nullable();
            $table->string('solicitud_oficina', 40)->nullable();
            $table->string('especificar_solicitud')->nullable();
            $table->string('entrega_medicamentos', 40)->nullable();
            $table->unsignedSmallInteger('cuantos_dias_entrega')->nullable();
            $table->json('control_medicacion')->nullable();
            $table->string('especificar_control_medicacion')->nullable();
            $table->string('almacenamiento', 40)->nullable();
            $table->text('descripcion_almacenamiento')->nullable();
            $table->text('distribucion_descripcion')->nullable();
            $table->boolean('distribucion_sistema_correcto')->nullable();
            $table->boolean('medicamentos_identificados')->nullable();
            $table->string('medicacion_prepara', 40)->nullable();
            $table->json('dias_especificar')->nullable();
            $table->string('quien_prepara', 40)->nullable();
            $table->string('revision_medicacion', 40)->nullable();
            $table->boolean('sistemas_liquidas')->nullable();
            $table->json('admin_realiza')->nullable();
            $table->boolean('registro_admin')->nullable();
            $table->string('especificar_registro_admin', 40)->nullable();
            $table->string('especificar_registro_admin_valor')->nullable();
            $table->json('info_registro_admin')->nullable();
            $table->boolean('auto_admin')->nullable();
            $table->string('especificar_auto_admin', 40)->nullable();
            $table->string('especificar_auto_admin_valor')->nullable();
            $table->string('destruccion_medicacion', 40)->nullable();
            $table->string('procedimiento', 40)->nullable();
            $table->unsignedSmallInteger('tiempo_meses')->nullable();
            $table->json('doc_archivo')->nullable();
            $table->boolean('consentimiento')->default(false);

            // Fuera del asistente
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamp('consent_at')->nullable();
            // La FK a center_invitations la añade el plan 4C, que crea esa tabla.
            $table->unsignedBigInteger('center_invitation_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'nombre_centro']);
        });

        Schema::create('center_pharmacy', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['center_id', 'pharmacy_id']);
        });

        // Técnicos asignados al centro.
        Schema::create('center_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['center_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_user');
        Schema::dropIfExists('center_pharmacy');
        Schema::dropIfExists('centers');
    }
};
