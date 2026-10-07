<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_events', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('type');
            $table->timestamp('processed_at');
        });

        Schema::create('tenant_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('reference', 60);
            $table->timestamp('sent_at');
            $table->unique(['tenant_id', 'type', 'reference']);
        });

        Schema::create('platform_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40)->index();
            $table->json('payload')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_events');
        Schema::dropIfExists('tenant_notices');
        Schema::dropIfExists('stripe_events');
    }
};
