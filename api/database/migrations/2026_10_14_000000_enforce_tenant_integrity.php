<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Integridad de datos (hito 7, §4.3). Antes de tocar el esquema comprueba que no hay filas que lo violen y, si las hay,
 * aborta: esta migración no corrige datos sola (hay que revisarlos a mano). La columna de equipo de Spatie es `team_id`
 * (config/permission.php, column_names.team_foreign_key).
 */
return new class extends Migration
{
    public function up(): void
    {
        $rolesWithoutTenant = DB::table('roles')
            ->where(fn (Builder $q) => $q->whereNull('team_id')->orWhereNotIn('team_id', DB::table('tenants')->select('id')))
            ->count();

        if ($rolesWithoutTenant > 0) {
            throw new RuntimeException("Hay {$rolesWithoutTenant} roles sin cliente o con un cliente que no existe. Revísalos a mano antes de migrar.");
        }

        $badUsers = DB::table('users')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where('is_superadmin', true)->whereNotNull('tenant_id'))
                ->orWhere(fn (Builder $w) => $w->where('is_superadmin', false)->whereNull('tenant_id')))
            ->count();

        if ($badUsers > 0) {
            throw new RuntimeException("Hay {$badUsers} usuarios super-administradores con cliente o usuarios normales sin cliente. Revísalos a mano antes de migrar.");
        }

        Schema::table('roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('team_id')->nullable(false)->change();
            $table->foreign('team_id')->references('id')->on('tenants')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE users ADD CONSTRAINT users_superadmin_tenant_check CHECK ((is_superadmin = 1 AND tenant_id IS NULL) OR (is_superadmin = 0 AND tenant_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_superadmin_tenant_check');

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropForeign(['team_id']);
            $table->unsignedBigInteger('team_id')->nullable()->change();
        });
    }
};
