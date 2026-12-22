<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AN-16 (D-232): the traffic source of the first visit, snapshotted into the request. Existing rows stay empty.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'referrer_host', 'landing_path', 'source_seen_at',
    ];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'referrer_host'] as $column) {
                $table->string($column, 100)->nullable();
            }

            $table->string('landing_path', 200)->nullable();
            $table->timestamp('source_seen_at')->nullable();
            $table->index(['utm_source', 'created_at'], 'orders_utm_source_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_utm_source_created_at_index');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
