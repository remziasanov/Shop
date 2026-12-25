<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SG-05: the token of the running build. A chain of jobs writes only while its token is the current one, so two builds
 * of a segment never mix their rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_segments', fn (Blueprint $table) => $table->string('build_token', 36)->nullable());
    }

    public function down(): void
    {
        Schema::table('customer_segments', fn (Blueprint $table) => $table->dropColumn('build_token'));
    }
};
