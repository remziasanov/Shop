<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FD-17: addresses waiting to be sent to IndexNow. The uniqueness is on the sha1 of the path: a 500-character utf8mb4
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
            $table->dateTime('created_at')->nullable();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('indexnow_urls');
    }
};
