<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (IX-02, IX-10): sources of the automatic import, the journal of runs and imports.exchange_source_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // IX-04: the folder of a source is storage/app/exchange/in/{code}/.
            $table->string('code', 32)->unique();
            $table->string('kind', 16);
            // Encrypted: the address may hold a key.
            $table->text('url')->nullable();
            $table->string('url_host')->nullable();
            $table->string('auth_header_name', 32)->nullable();
            $table->text('auth_header_value')->nullable();
            $table->string('format', 16);
            $table->text('mapping')->nullable();
            $table->text('options')->nullable();
            $table->text('mapping_headers')->nullable();
            $table->string('schedule', 16)->default('hourly');
            $table->unsignedTinyInteger('daily_at')->nullable();
            $table->string('missing_units', 8)->default('keep');
            $table->boolean('is_active')->default(true);
            $table->dateTime('last_checked_at')->nullable();
            $table->dateTime('last_changed_at')->nullable();
            $table->string('last_etag')->nullable();
            $table->char('last_sha256', 64)->nullable();
            $table->unsignedInteger('failures_in_row')->default(0);
            $table->dateTime('paused_at')->nullable();
            $table->string('pause_reason', 24)->nullable();
            $table->timestamps();
        });

        Schema::table('imports', function (Blueprint $table): void {
            $table->foreignId('exchange_source_id')->nullable()->constrained('exchange_sources')->nullOnDelete();
        });

        Schema::create('exchange_runs', function (Blueprint $table): void {
            $table->id();
            // Null: a run of the order export.
            $table->foreignId('exchange_source_id')->nullable()->constrained('exchange_sources')->cascadeOnDelete();
            $table->string('direction', 8);
            $table->string('state', 16);
            $table->foreignId('import_id')->nullable()->constrained('imports')->nullOnDelete();
            $table->foreignId('export_id')->nullable()->constrained('exports')->nullOnDelete();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->unsignedInteger('rows')->nullable();
            // A translation key, never the text of a server error.
            $table->string('message_key', 190)->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();

            $table->index(['exchange_source_id', 'id']);
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_runs');

        Schema::table('imports', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('exchange_source_id');
        });

        Schema::dropIfExists('exchange_sources');
    }
};
