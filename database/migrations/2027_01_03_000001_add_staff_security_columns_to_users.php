<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 35 (TF-02, LJ-13): the second step of the staff sign-in and «end all sessions».
 */
return new class extends Migration
{
    private const COLUMNS = [
        'app_authentication_secret',
        'app_authentication_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_grace_started_at',
        'two_factor_was_protected',
        'sessions_ended_at',
        'remember_token_issued_at',
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('two_factor_grace_started_at')->nullable();
            $table->boolean('two_factor_was_protected')->default(false);
            $table->timestamp('sessions_ended_at')->nullable();
            // TF-11: since when the «remember me» token is the current one.
            $table->timestamp('remember_token_issued_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
