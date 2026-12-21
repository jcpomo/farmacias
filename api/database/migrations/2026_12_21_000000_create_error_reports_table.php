<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de errores (hito 8, §3.1). Tabla de plataforma: no es de cliente (el cliente, si lo hay, va en
 * `last_context.tenant_id`), así que no entra en purgadores, exportación ni TENANT_TABLES.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_reports', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 40)->unique();
            $table->string('source', 20);
            $table->string('exception_class');
            $table->string('message', 1000);
            $table->string('file')->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->text('trace')->nullable();
            $table->json('last_context')->nullable();
            $table->unsignedInteger('occurrences')->default(0);
            $table->unsignedInteger('occurrences_since_alert')->default(0);
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('last_alerted_at')->nullable();
            $table->timestamps();
            $table->index('last_seen_at');
            $table->index(['source', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_reports');
    }
};
