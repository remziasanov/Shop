<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LP-02, LP-39: the points account, lots, append-only journal and referral invitations (parts 2 and 3 of stage 34).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->cascadeOnDelete();
            $table->unsignedInteger('balance')->default(0);
            $table->unsignedInteger('pending')->default(0);
            $table->unsignedInteger('debt')->default(0);
            $table->unsignedInteger('earned_total')->default(0);
            $table->unsignedInteger('spent_total')->default(0);
            $table->dateTime('expiry_notified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('loyalty_lots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('source', 24);
            $table->unsignedInteger('amount');
            $table->unsignedInteger('remaining');
            $table->dateTime('available_at');
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'closed_at', 'expires_at', 'id'], 'loyalty_lots_spend_index');
            $table->index(['closed_at', 'available_at'], 'loyalty_lots_activate_index');
            $table->index(['closed_at', 'expires_at'], 'loyalty_lots_expire_index');
        });

        Schema::create('loyalty_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->integer('points');
            $table->integer('total_after');
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('order_return_id')->nullable()->constrained('order_returns')->nullOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained('loyalty_lots')->nullOnDelete();
            // D-350: JSON «which lots the points came from»; parsed in PHP only.
            $table->text('lots')->nullable();
            $table->decimal('base', 12, 2)->nullable();
            $table->decimal('percent', 5, 2)->nullable();
            $table->decimal('multiplier', 5, 2)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('comment', 255)->nullable();
            $table->dateTime('created_at');

            $table->index(['customer_id', 'id'], 'loyalty_tx_customer_index');
            $table->index(['kind', 'created_at'], 'loyalty_tx_kind_index');
        });

        Schema::create('loyalty_referrals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('referrer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('friend_id')->unique()->constrained('customers')->cascadeOnDelete();
            $table->string('status', 16)->default('registered');
            $table->string('reject_reason', 24)->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->unsignedInteger('friend_points')->default(0);
            $table->unsignedInteger('referrer_points')->default(0);
            $table->char('friend_phone_hash', 64)->nullable();
            $table->string('review_flags', 64)->nullable();
            $table->dateTime('qualified_at')->nullable();
            $table->dateTime('rewarded_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['referrer_id', 'status'], 'loyalty_referrals_referrer_index');
            $table->index(['status', 'created_at'], 'loyalty_referrals_status_index');
            $table->index('friend_phone_hash', 'loyalty_referrals_phone_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_referrals');
        Schema::dropIfExists('loyalty_transactions');
        Schema::dropIfExists('loyalty_lots');
        Schema::dropIfExists('loyalty_accounts');
    }
};
