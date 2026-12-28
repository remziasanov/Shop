<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (CO-02, CP-02): company members, the columns of companies, customers and carts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_company_id')->constrained('customer_companies')->cascadeOnDelete();
            // Null until the invitation is accepted.
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
            $table->string('role', 16);
            $table->string('status', 24);
            $table->boolean('sees_all_orders')->default(false);
            $table->boolean('notify_on_orders')->default(false);
            $table->string('invited_email')->nullable();
            $table->char('invite_token_hash', 64)->nullable()->index();
            $table->dateTime('invite_expires_at')->nullable();
            $table->decimal('order_limit', 12, 2)->nullable();
            $table->foreignId('invited_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->dateTime('joined_at')->nullable();
            $table->timestamps();

            $table->unique(['customer_company_id', 'customer_id']);
            $table->index('invited_email');
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->boolean('is_blocked')->default(false);
            $table->text('blocked_reason')->nullable();
            $table->foreignId('customer_group_id')->nullable()->constrained('customer_groups')->nullOnDelete();
            $table->foreignId('price_list_id')->nullable()->constrained('price_lists')->nullOnDelete();
            $table->dateTime('archived_at')->nullable();
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->foreignId('price_list_id')->nullable()->constrained('price_lists')->nullOnDelete();
            $table->foreignId('active_company_id')->nullable()->constrained('customer_companies')->nullOnDelete();
            // NF-176: «has a membership other than the own single company»; written by CompanyAccess.
            $table->boolean('in_companies')->default(false);
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->foreignId('customer_company_id')->nullable()->constrained('customer_companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_company_id');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('active_company_id');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('price_list_id');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn('in_companies');
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('price_list_id');
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_group_id');
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->dropColumn(['is_blocked', 'blocked_reason', 'archived_at']);
        });

        Schema::dropIfExists('company_members');
    }
};
