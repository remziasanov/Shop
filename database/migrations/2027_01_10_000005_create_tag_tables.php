<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (AR-02): tags of requests and customers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->string('name', 40);
            $table->string('tone', 16);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['kind', 'name']);
        });

        Schema::create('order_tag', function (Blueprint $table): void {
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('automation_rule_id')->nullable()->constrained('automation_rules')->nullOnDelete();
            $table->dateTime('created_at')->nullable();

            $table->primary(['order_id', 'tag_id']);
            $table->index('tag_id');
        });

        Schema::create('customer_tag', function (Blueprint $table): void {
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('automation_rule_id')->nullable()->constrained('automation_rules')->nullOnDelete();
            $table->dateTime('created_at')->nullable();

            $table->primary(['customer_id', 'tag_id']);
            $table->index('tag_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_tag');
        Schema::dropIfExists('order_tag');
        Schema::dropIfExists('tags');
    }
};
