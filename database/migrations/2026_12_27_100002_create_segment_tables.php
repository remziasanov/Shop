<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-123 (SG-02, SG-04, SG-05): segments, their built members and the per-customer figures.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_stats', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->primary();
            $table->unsignedInteger('orders_count')->default(0);
            // Kopecks (SG-04).
            $table->bigInteger('orders_total')->default(0);
            $table->dateTime('first_order_at')->nullable();
            $table->dateTime('last_order_at')->nullable();
            $table->foreignId('last_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('last_channel', 16)->nullable();
            $table->dateTime('calculated_at')->nullable();

            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
            $table->index(['last_order_at', 'customer_id']);
            $table->index(['orders_count', 'customer_id']);
            $table->index(['orders_total', 'customer_id']);
        });

        Schema::create('customer_segments', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 500)->nullable();
            $table->json('conditions');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('members_count')->nullable();
            $table->dateTime('built_at')->nullable();
            $table->unsignedInteger('build_no')->default(0);
            $table->string('build_state', 16)->default('idle');
            $table->dateTime('build_started_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('customer_segment_members', function (Blueprint $table): void {
            $table->foreignId('segment_id')->constrained('customer_segments')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->unsignedInteger('build_no');

            $table->primary(['segment_id', 'customer_id', 'build_no']);
            $table->index(['customer_id', 'segment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_segment_members');
        Schema::dropIfExists('customer_segments');
        Schema::dropIfExists('customer_stats');
    }
};
