<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RP-21 (D-243): saved admin table views; `user_id` null = shared. The column is `table_key`, not `table`, which would
 * clash with the protected `$table` property of Eloquent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_table_views', function (Blueprint $table): void {
            $table->id();
            $table->string('table_key', 16);
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('state');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['table_key', 'user_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_table_views');
    }
};
