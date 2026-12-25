<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SH-02, TK-02: shipments and their tracking events (NF-134). The recipient is never stored here. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique('shipments_uuid_unique');
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('carrier', 16);
            $table->string('environment', 16);
            $table->string('state', 16);
            $table->boolean('is_manual')->default(false);
            $table->string('carrier_ref', 64)->nullable();
            $table->string('tracking_number', 64)->nullable();
            $table->string('service', 16)->nullable();
            $table->string('tariff_code', 40)->nullable();
            $table->string('tariff_name', 150)->nullable();
            $table->string('pickup_point_code', 64)->nullable();
            $table->unsignedInteger('weight_g')->nullable();
            $table->unsignedInteger('length_mm')->nullable();
            $table->unsignedInteger('width_mm')->nullable();
            $table->unsignedInteger('height_mm')->nullable();
            $table->decimal('declared_value', 12, 2)->nullable();
            $table->decimal('cod_amount', 12, 2)->default(0);
            $table->decimal('carrier_cost', 12, 2)->nullable();
            $table->string('carrier_comment', 200)->nullable();
            $table->boolean('notify_customer')->default(false);
            $table->string('label_path', 255)->nullable();
            $table->unsignedSmallInteger('label_attempts')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->string('error_text', 300)->nullable();
            $table->string('delivery_state', 16)->nullable();
            $table->timestamp('delivery_state_at')->nullable();
            $table->string('carrier_status_code', 64)->nullable();
            $table->string('carrier_status_text', 200)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedSmallInteger('check_failures')->default(0);
            $table->string('problem', 24)->nullable();
            $table->timestamp('problem_at')->nullable();
            $table->timestamp('problem_resolved_at')->nullable();
            $table->timestamp('tracking_stopped_at')->nullable();
            $table->date('storage_until')->nullable();
            $table->timestamp('arrived_notified_at')->nullable();
            $table->timestamp('courier_notified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'id'], 'shipments_order_index');
            $table->index(['state', 'next_check_at'], 'shipments_poll_index');
            $table->index(['carrier', 'tracking_number'], 'shipments_tracking_index');
        });

        Schema::create('shipment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->string('delivery_state', 16);
            $table->string('code', 64);
            $table->string('text', 200)->nullable();
            $table->string('place', 100)->nullable();
            // Not a TIMESTAMP: MySQL 5.7 would give the first one an automatic update.
            $table->dateTime('happened_at');
            $table->timestamp('created_at')->nullable();

            $table->unique(['shipment_id', 'code', 'happened_at'], 'shipment_events_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
        Schema::dropIfExists('shipments');
    }
};
