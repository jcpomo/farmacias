<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incidencias (hito 6B, §3.1). La línea de tiempo (comentarios y cambios de estado) es incident_comments con un `type`.
 * Los textos HTML van cifrados con el cast `encrypted`: mediumText, porque un HTML de 20 000 caracteres cifrado no cabe
 * en un TEXT. Las FK hacia users son restrict: los usuarios solo se borran de verdad en la purga, que borra antes las
 * incidencias (IncidentsPurger). Los adjuntos van en `files` (categoría attachment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->foreignId('center_id')->constrained()->restrictOnDelete();
            $table->date('incident_date');
            $table->string('title', 160);
            $table->mediumText('description');
            $table->string('status', 20)->default('open');
            $table->mediumText('resolution_notes')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'center_id']);
            $table->index(['tenant_id', 'incident_date']);
        });

        Schema::create('incident_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 20);
            $table->mediumText('body')->nullable();
            $table->string('status_from', 20)->nullable();
            $table->string('status_to', 20)->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();

            $table->index(['incident_id', 'created_at']);
        });

        Schema::create('incident_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            // null: la mención está en la descripción.
            $table->foreignId('incident_comment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            // Nombre explícito: el automático roza el límite de 64 caracteres de MariaDB. Con incident_comment_id NULL
            // (menciones de la descripción) MariaDB admite duplicados: la unicidad la garantiza IncidentMentions::sync,
            // que siempre se ejecuta con la fila de la incidencia bloqueada (lockForUpdate). Sin columna generada.
            $table->unique(['incident_id', 'incident_comment_id', 'user_id'], 'incident_mentions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_mentions');
        Schema::dropIfExists('incident_comments');
        Schema::dropIfExists('incidents');
    }
};
