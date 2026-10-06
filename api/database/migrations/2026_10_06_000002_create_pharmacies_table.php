<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pharmacies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('nif', 20)->nullable();
            $table->string('pharmacy_number', 50)->nullable();
            $table->string('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->string('zip_code', 10)->nullable();
            $table->string('country', 100)->nullable()->default('España');
            $table->string('phone', 30)->nullable();
            $table->string('website')->nullable();
            $table->string('iban', 34)->nullable();
            $table->string('owner_name')->nullable();
            $table->string('owner_last_name')->nullable();
            $table->string('professional_college')->nullable();
            $table->string('collegiate_number', 50)->nullable();
            $table->string('owner_phone', 30)->nullable();
            $table->string('owner_email')->nullable();
            foreach (['order_manager', 'order_manager_2', 'robot_manager', 'robot_manager_2'] as $prefix) {
                $table->string($prefix)->nullable();
                $table->string($prefix.'_phone', 30)->nullable();
                $table->string($prefix.'_email')->nullable();
            }
            $table->boolean('has_robot')->default(false);
            $table->boolean('has_robot_space')->default(false);
            $table->decimal('robot_space_area', 8, 2)->nullable();
            $table->unsignedSmallInteger('num_technicians')->nullable();
            $table->unsignedSmallInteger('num_pharmacists')->nullable();
            $table->boolean('has_spd_experience')->default(false);
            $table->unsignedInteger('num_spd_patients')->nullable();
            $table->string('current_system')->nullable();
            $table->json('pharmacy_systems')->nullable();
            $table->boolean('has_center_management_experience')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('pharmacy_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['pharmacy_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pharmacy_user');
        Schema::dropIfExists('pharmacies');
    }
};
