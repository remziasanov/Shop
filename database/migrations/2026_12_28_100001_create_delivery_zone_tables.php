<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** DZ-04, DZ-05: delivery zones, their places and tariffs (NF-134). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('is_active')->default(true);
            // At most one zone is «Остальные адреса»; the service keeps that rule.
            $table->boolean('is_default')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('delivery_zone_places', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('zone_id')->constrained('delivery_zones')->cascadeOnDelete();
            $table->string('type', 16);
            // Empty strings instead of NULL, so the unique index really keeps one place in one zone: a postal prefix
            // has no region, a whole region has no value.
            $table->string('region_code', 8)->default('');
            $table->string('value', 100)->default('');
            $table->timestamps();

            $table->unique(['type', 'region_code', 'value'], 'delivery_zone_places_unique');
        });

        Schema::create('delivery_zone_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('zone_id')->constrained('delivery_zones')->cascadeOnDelete();
            $table->string('method_code', 191);
            // 0 = any weight (not NULL, so that the unique index covers these rows too); the model reads it as null.
            $table->unsignedInteger('weight_to_g')->default(0);
            $table->decimal('price', 12, 2);
            $table->unsignedSmallInteger('days_min')->nullable();
            $table->unsignedSmallInteger('days_max')->nullable();
            $table->decimal('extra_per_kg', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['zone_id', 'method_code', 'weight_to_g'], 'delivery_zone_rates_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zone_rates');
        Schema::dropIfExists('delivery_zone_places');
        Schema::dropIfExists('delivery_zones');
    }
};
