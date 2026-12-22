<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FD-17: addresses waiting for IndexNow and those sent recently. The uniqueness is on the sha1 of the path: a 500-character utf8mb4
 * column does not fit the index key limit of MySQL 5.7.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('indexnow_urls', function (Blueprint $table): void {
            $table->id();
            $table->string('path', 500);
            $table->char('path_hash', 40)->unique();
            $table->unsignedTinyInteger('attempts')->default(0);
            // A sent row is kept: the daily limit is counted by `sent_at` (FD-20), not by a counter in the cache.
            $table->boolean('is_queued')->default(true);
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['is_queued', 'created_at']);
            $table->index('sent_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('indexnow_urls');
    }
};
