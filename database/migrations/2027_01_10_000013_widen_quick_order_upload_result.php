<?php

declare(strict_types=1);

use App\Support\Stage36RollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QO-03: the rows of a file of up to `quick_order_file_rows` lines (500 by default, up to 5000) do not fit into 64 KB of MySQL TEXT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quick_order_uploads', function (Blueprint $table): void {
            $table->mediumText('result')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Sorts after the guarding migration of the stage, so it is rolled back first: the same check, before anything.
        Stage36RollbackGuard::assertAllowed();

        // The rows live for a day; a too long result cannot be cut down to TEXT.
        Schema::table('quick_order_uploads', function (Blueprint $table): void {
            $table->text('result')->nullable()->change();
        });
    }
};
