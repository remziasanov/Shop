<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PP-02, PP-03, PP-05: the shop copy of pickup points, cities and sync reports (NF-134). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pickup_points', function (Blueprint $table): void {
            $table->id();
            $table->string('carrier', 16);
            $table->string('code', 64);
            $table->string('type', 16);
            $table->string('name', 150);
            $table->string('region_code', 8)->nullable();
            $table->string('city', 100);
            $table->string('city_key', 150);
            $table->string('carrier_city_code', 40)->nullable();
            $table->string('postal_code', 6)->nullable();
            $table->string('address', 300);
            $table->string('address_key', 150);
            $table->decimal('lat', 9, 6)->nullable();
            $table->decimal('lon', 9, 6)->nullable();
            $table->string('work_time', 300)->nullable();
            $table->string('phone', 60)->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedInteger('max_weight_g')->nullable();
            $table->unsignedInteger('max_side_mm')->nullable();
            $table->boolean('cash')->nullable();
            $table->boolean('card')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('hidden_by_staff')->default(false);
            $table->unsignedInteger('sync_no')->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['carrier', 'code'], 'pickup_points_code_unique');
            $table->index(['carrier', 'city_key', 'is_active'], 'pickup_points_carrier_city_index');
            $table->index(['city_key', 'is_active'], 'pickup_points_city_index');
            $table->index(['carrier', 'sync_no'], 'pickup_points_sync_index');
        });

        Schema::create('delivery_cities', function (Blueprint $table): void {
            $table->id();
            $table->string('region_code', 8);
            $table->string('name', 100);
            $table->string('city_key', 150);
            $table->string('postal_code', 6)->nullable();
            $table->decimal('lat', 9, 6)->nullable();
            $table->decimal('lon', 9, 6)->nullable();
            $table->json('carrier_codes')->nullable();
            $table->unsignedInteger('points_count')->default(0);
            $table->timestamps();

            $table->unique(['region_code', 'city_key'], 'delivery_cities_unique');
            $table->index('city_key', 'delivery_cities_key_index');
        });

        Schema::create('delivery_sync_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('carrier', 16);
            $table->unsignedInteger('sync_no');
            $table->string('state', 16);
            $table->json('cursor')->nullable();
            $table->unsignedInteger('loaded')->default(0);
            $table->unsignedInteger('added')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('deactivated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 300)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['carrier', 'sync_no'], 'delivery_sync_runs_unique');
            $table->index(['carrier', 'state'], 'delivery_sync_runs_state_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_sync_runs');
        Schema::dropIfExists('delivery_cities');
        Schema::dropIfExists('pickup_points');
    }
};
