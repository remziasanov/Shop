<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FD-09: state of the YML feed builds. `trigger` and `cursor` are reserved words of MySQL: the query builder quotes them,
 * raw SQL has to quote them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feed_builds', function (Blueprint $table): void {
            $table->id();
            $table->uuid('run')->unique();
            $table->string('status', 20);
            $table->string('trigger', 20);
            $table->unsignedBigInteger('cursor')->default(0);
            $table->unsignedInteger('offers_count')->default(0);
            $table->json('skipped')->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('error')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_builds');
    }
};
