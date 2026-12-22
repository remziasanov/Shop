<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SR-05: aggregated searches that found nothing; no visitor data at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_misses', function (Blueprint $table): void {
            $table->id();
            $table->string('query', 64)->unique();
            $table->unsignedInteger('hits')->default(1);
            $table->dateTime('last_seen_at');
            $table->dateTime('created_at')->nullable();

            $table->index('hits');
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_misses');
    }
};
