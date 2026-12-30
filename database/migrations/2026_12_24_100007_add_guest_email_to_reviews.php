<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RV-25: the confirmed e-mail of a guest author, encrypted, only to tell the guest about the review. It is never shown,
 * exported or compared (the author key is an HMAC); erased with the account (RV-29).
 */
return new class extends Migration
{
    public function up(): void
    {
        // The file was renamed: a database that ran it under the old name already has the column.
        if (! Schema::hasColumn('reviews', 'notify_email')) {
            Schema::table('reviews', function (Blueprint $table): void {
                $table->text('notify_email')->nullable();
            });
        }
    }

    public function down(): void
    {
        // The table may be gone already when the whole stage is rolled back.
        if (Schema::hasColumn('reviews', 'notify_email')) {
            Schema::table('reviews', function (Blueprint $table): void {
                $table->dropColumn('notify_email');
            });
        }
    }
};
