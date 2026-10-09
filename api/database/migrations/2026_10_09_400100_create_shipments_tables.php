<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Albaranes (hito 5, §3.1). Todas las tablas llevan tenant_id, también las hijas. La firma y las fotos van en `files`
 * (categorías signature y photo): la tabla shipment_photos de fase 1 no se crea. shipment_locations queda vacía hasta
 * la fase 2 (GPS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('code', 20);
            $table->string('type', 20);
            $table->string('status', 20)->default('draft');
            // restrict: un centro o una farmacia con albaranes no se borra físicamente (la purga borra antes los albaranes).
            $table->foreignId('pharmacy_id')->constrained()->restrictOnDelete();
            $table->foreignId('center_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            // Reservada para el tipo domicilio (fuera de este hito).
            $table->json('destination')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('departed_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedSmallInteger('num_packages')->default(0);
            $table->unsignedSmallInteger('num_containers')->default(0);
            $table->string('container_serials')->nullable();
            $table->boolean('has_food_box')->default(false);
            $table->boolean('has_diapers')->default(false);
            $table->string('other_products', 500)->nullable();
            $table->boolean('documentation_included')->default(false);
            $table->boolean('has_room_cooler')->default(false);
            $table->string('room_cooler_serial', 100)->nullable();
            $table->boolean('has_cold_chain_cooler')->default(false);
            $table->string('cold_chain_cooler_serial', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // pharmacy_id, center_id y driver_id ya tienen índice por su clave ajena.
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'scheduled_at']);
        });

        Schema::create('shipment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('name');
            $table->string('national_code', 20)->nullable();
            $table->unsignedInteger('quantity');
            $table->string('batch', 100)->nullable();
            $table->date('expiry_date')->nullable();
            $table->boolean('requires_cold_chain')->default(false);
            $table->boolean('is_returned')->default(false);
            $table->string('return_reason', 500)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['shipment_id', 'position']);
        });

        Schema::create('shipment_temperature_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('cooler_type', 20);
            $table->decimal('temp_celsius', 5, 2);
            $table->timestamp('recorded_at');
            $table->boolean('is_out_of_range')->default(false);
            $table->string('source', 20)->default('manual');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['shipment_id', 'recorded_at']);
        });

        Schema::create('shipment_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('signer_name');
            $table->string('signer_id_document', 50)->nullable();
            $table->timestamp('signed_at');
            // restrict: la fila de la firma se borra antes que su File (ShipmentService::forceDelete y ShipmentsPurger).
            $table->foreignId('file_id')->constrained('files')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['shipment_id', 'type']);
        });

        Schema::create('shipment_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamp('changed_at');
            $table->index(['shipment_id', 'changed_at']);
        });

        Schema::create('shipment_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->decimal('speed', 8, 2)->nullable();
            $table->timestamp('recorded_at');
            $table->index(['shipment_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_locations');
        Schema::dropIfExists('shipment_status_history');
        Schema::dropIfExists('shipment_signatures');
        Schema::dropIfExists('shipment_temperature_logs');
        Schema::dropIfExists('shipment_items');
        Schema::dropIfExists('shipments');
    }
};
