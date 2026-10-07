<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('billing_status', 20)->default('trialing')->index()->after('status');
            $table->timestamp('billing_blocked_at')->nullable();
            $table->timestamp('purge_scheduled_at')->nullable()->index();
            $table->unsignedSmallInteger('max_pharmacies')->default(1);
            $table->unsignedSmallInteger('max_centers')->default(0);
            $table->unsignedSmallInteger('max_users')->default(1);
            $table->string('billing_email')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['billing_status', 'billing_blocked_at', 'purge_scheduled_at', 'max_pharmacies', 'max_centers', 'max_users', 'billing_email']);
        });
    }
};
