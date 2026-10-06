<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_requests', function (Blueprint $table) {
            $table->id();
            $table->string('contact_name');
            $table->string('pharmacy_name');
            $table->string('email');
            $table->string('phone', 30);
            $table->string('province', 100)->nullable();
            $table->unsignedSmallInteger('num_pharmacies')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('privacy_accepted_at');
            $table->string('status', 20)->default('new')->index();
            $table->text('internal_notes')->nullable();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_requests');
    }
};
