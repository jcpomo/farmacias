<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('center_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            // Solo el hash SHA-256 del token: el token en claro no se guarda nunca.
            $table->char('token_hash', 64)->unique();
            $table->json('pharmacy_ids');
            $table->string('email')->nullable();
            // dateTime y no timestamp: en MariaDB el primer TIMESTAMP NOT NULL recibe ON UPDATE CURRENT_TIMESTAMP
            // y cada cambio de la fila (usarla, revocarla) movería la caducidad.
            $table->dateTime('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('center_id')->nullable()->constrained('centers')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
        });

        // 4A crea centers.center_invitation_id con un índice normal y sin FK porque esta tabla aún no existía.
        Schema::table('centers', function (Blueprint $table) {
            // Una invitación crea como mucho un centro, aunque fallara el bloqueo. El único sustituye al índice normal
            // de 4A (centers_center_invitation_id_index) y la FK lo reutiliza.
            $table->dropIndex(['center_invitation_id']);
            $table->unique('center_invitation_id');
            $table->foreign('center_invitation_id')->references('id')->on('center_invitations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropForeign(['center_invitation_id']);
            $table->dropUnique(['center_invitation_id']);
            $table->index('center_invitation_id');
        });

        Schema::dropIfExists('center_invitations');
    }
};
