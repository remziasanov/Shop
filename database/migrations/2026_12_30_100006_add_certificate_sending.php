<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GC-31: when and where the certificate letter was last sent (the card and the «once in 10 minutes» limit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gift_certificates', function (Blueprint $table): void {
            $table->dateTime('sent_at')->nullable();
            $table->string('sent_email', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gift_certificates', function (Blueprint $table): void {
            $table->dropColumn(['sent_at', 'sent_email']);
        });
    }
};
