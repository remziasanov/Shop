<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GC-13: the payment method an order had before «Подарочный сертификат» replaced it (the certificate covered it whole),
 * so that it comes back with the money due. Null: never replaced; '' : there was none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('certificate_payment_method', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('certificate_payment_method');
        });
    }
};
