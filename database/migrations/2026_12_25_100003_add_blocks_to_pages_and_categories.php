<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PB-02: page blocks of static pages and categories; null = no blocks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table): void {
            $table->json('blocks')->nullable();
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->json('blocks_top')->nullable();
            $table->json('blocks_bottom')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table): void {
            $table->dropColumn('blocks');
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->dropColumn(['blocks_top', 'blocks_bottom']);
        });
    }
};
