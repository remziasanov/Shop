<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API-06: the order pages of the API (`type = ?`, ordered by `updated_at, id`) are read from the index, without a filesort.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['type', 'updated_at', 'id'], 'orders_type_updated_at_id_index');
        });
    }

    public function down(): void
    {
        Stage36RollbackGuard::assertAllowed();

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_type_updated_at_id_index');
        });
    }
};
