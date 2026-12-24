<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DS-18, DS-25: the automatic discount rules with their targets and customer groups, and the snapshot of the rules
 * applied to an order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('public_name', 80)->nullable();
            $table->boolean('is_active')->default(false);
            $table->dateTime('archived_at')->nullable();
            $table->string('type', 16);
            $table->decimal('value', 12, 2)->default(0);
            $table->unsignedSmallInteger('buy_qty')->nullable();
            $table->unsignedSmallInteger('max_repeats')->nullable();
            $table->string('scope', 16)->default('all');
            $table->boolean('include_subcategories')->default(true);
            $table->decimal('min_subtotal', 12, 2)->nullable();
            $table->unsignedInteger('min_qty')->nullable();
            $table->json('channels')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->unsignedSmallInteger('priority')->default(100);
            $table->boolean('stackable')->default(false);
            $table->boolean('combines_with_promo')->default(false);
            $table->boolean('applies_to_discounted')->default(false);
            $table->decimal('max_discount', 12, 2)->nullable();
            $table->boolean('show_hint')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'priority']);
        });

        Schema::create('discount_rule_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discount_rule_id')->constrained('discount_rules')->cascadeOnDelete();
            $table->string('target_type', 16);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_value')->nullable();

            $table->index(['discount_rule_id', 'target_type']);
        });

        Schema::create('discount_rule_group', function (Blueprint $table): void {
            $table->foreignId('discount_rule_id')->constrained('discount_rules')->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained('customer_groups')->cascadeOnDelete();

            $table->primary(['discount_rule_id', 'customer_group_id']);
        });

        Schema::create('order_discounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('discount_rule_id')->nullable()->constrained('discount_rules')->nullOnDelete();
            $table->string('name', 80);
            $table->string('type', 16);
            $table->decimal('value', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->unsignedSmallInteger('position')->default(0);

            // DS-21: the statistics of a rule.
            $table->index(['discount_rule_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_discounts');
        Schema::dropIfExists('discount_rule_group');
        Schema::dropIfExists('discount_rule_targets');
        Schema::dropIfExists('discount_rules');
    }
};
