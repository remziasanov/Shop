<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (AR-03, AR-07): automation rules and their journal; one run per rule, subject and event key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('trigger', 32);
            $table->text('conditions');
            $table->text('actions');
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->unsignedInteger('fired_count')->default(0);
            $table->dateTime('last_fired_at')->nullable();
            $table->unsignedInteger('failures_in_row')->default(0);
            $table->dateTime('paused_until')->nullable();
            $table->string('disabled_reason', 24)->nullable();
            // AR-04: the staff member who was assigned last («по очереди»).
            $table->unsignedBigInteger('round_robin_cursor')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('automation_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_rule_id')->constrained('automation_rules')->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('subject_type', 32);
            $table->unsignedBigInteger('subject_id');
            $table->string('event_key', 64);
            // Null while the actions run.
            $table->string('result', 16)->nullable();
            $table->text('results')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->unique(['automation_rule_id', 'subject_type', 'subject_id', 'event_key'], 'automation_runs_once_unique');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rules');
    }
};
