<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** DL-12, DL-14, AH-03: delivery data of an order, the request journal and the daily counters (NF-134). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique('order_deliveries_order_unique')->constrained('orders')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('method_code', 191);
            $table->string('carrier', 16)->nullable();
            $table->string('service', 16)->nullable();
            $table->string('tariff_code', 40)->nullable();
            $table->string('tariff_name', 150)->nullable();
            $table->foreignId('zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            $table->string('zone_name', 100)->nullable();
            $table->string('region_code', 8)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('city_key', 150)->nullable();
            $table->string('postal_code', 6)->nullable();
            $table->string('carrier_city_code', 40)->nullable();
            $table->foreignId('pickup_point_id')->nullable()->constrained('pickup_points')->nullOnDelete();
            $table->string('pickup_point_code', 64)->nullable();
            $table->json('pickup_point')->nullable();
            $table->timestamp('pickup_point_gone_at')->nullable();
            $table->unsignedInteger('weight_g')->nullable();
            $table->unsignedInteger('length_mm')->nullable();
            $table->unsignedInteger('width_mm')->nullable();
            $table->unsignedInteger('height_mm')->nullable();
            $table->decimal('carrier_price', 12, 2)->nullable();
            $table->decimal('calculated_price', 12, 2)->nullable();
            $table->string('price_source', 16);
            $table->boolean('price_confirmed')->default(true);
            $table->unsignedSmallInteger('days_min')->nullable();
            $table->unsignedSmallInteger('days_max')->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->timestamps();

            $table->index(['price_confirmed', 'order_id'], 'order_deliveries_confirmed_index');
        });

        Schema::create('delivery_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('carrier', 16);
            $table->string('operation', 16);
            $table->string('outcome', 16);
            $table->string('failure_kind', 16)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('shipment_id')->nullable()->constrained('shipments')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index('created_at', 'delivery_requests_created_index');
            $table->index(['carrier', 'created_at'], 'delivery_requests_carrier_index');
        });

        Schema::create('delivery_counters', function (Blueprint $table): void {
            $table->date('day');
            $table->string('name', 32);
            $table->unsignedInteger('value')->default(0);

            $table->primary(['day', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_counters');
        Schema::dropIfExists('delivery_requests');
        Schema::dropIfExists('order_deliveries');
    }
};
