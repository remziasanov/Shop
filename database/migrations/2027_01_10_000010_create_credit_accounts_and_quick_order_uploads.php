<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (CR-02, QO-03): terms of deferred payment and the large quick order files being processed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_accounts', function (Blueprint $table): void {
            $table->id();
            // Exactly one of the two is filled (checked by the credit service); one account per owner.
            $table->foreignId('customer_id')->nullable()->unique()->constrained('customers')->cascadeOnDelete();
            $table->foreignId('customer_company_id')->nullable()->unique()->constrained('customer_companies')->cascadeOnDelete();
            $table->decimal('credit_limit', 12, 2)->default(0);
            $table->unsignedSmallInteger('term_days');
            $table->boolean('is_active')->default(true);
            $table->text('note')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('quick_order_uploads', function (Blueprint $table): void {
            $table->id();
            // A guest (quick_order_guests) has a cart but no customer.
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
            $table->foreignId('cart_id')->nullable()->constrained('carts')->cascadeOnDelete();
            $table->string('path');
            $table->string('status', 16);
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_done')->default(0);
            $table->text('result')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_order_uploads');
        Schema::dropIfExists('credit_accounts');
    }
};
