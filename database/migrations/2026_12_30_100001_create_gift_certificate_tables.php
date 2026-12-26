<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GC-02, GC-04, GC-06: gift certificates, their append-only journal and batches; the public number sequence.
 * A certificate is never deleted, its journal rows keep it (restrict).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gift_certificate_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->unsignedInteger('count');
            $table->decimal('amount', 12, 2);
            $table->dateTime('expires_at')->nullable();
            $table->string('basis', 16);
            $table->string('reason', 255);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('issued')->default(0);
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['issued_by_user_id', 'created_at'], 'gc_batches_author_index');
        });

        Schema::create('gift_certificates', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 20)->unique();
            // D-342: the code itself is stored only encrypted; the hash finds it.
            $table->char('code_hash', 64)->unique();
            $table->text('code_encrypted');
            $table->char('code_tail', 4);
            $table->decimal('initial_amount', 12, 2);
            $table->decimal('balance', 12, 2);
            $table->string('status', 16)->default('active');
            $table->dateTime('expires_at')->nullable();
            $table->string('basis', 16);
            $table->string('reason', 255);
            $table->decimal('sale_amount', 12, 2)->nullable();
            $table->string('sale_document', 100)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('recipient_name', 100)->nullable();
            $table->string('recipient_email', 255)->nullable();
            $table->string('message', 500)->nullable();
            $table->foreignId('batch_id')->nullable()->constrained('gift_certificate_batches')->restrictOnDelete();
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('blocked_at')->nullable();
            $table->string('blocked_reason', 255)->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('expiry_notified_at')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();

            $table->index(['status', 'expires_at'], 'gc_status_expires_index');
            $table->index('created_at', 'gc_created_index');
        });

        Schema::create('gift_certificate_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gift_certificate_id')->constrained('gift_certificates')->restrictOnDelete();
            $table->string('kind', 16);
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('order_return_id')->nullable()->constrained('order_returns')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('comment', 255)->nullable();
            $table->dateTime('created_at');

            $table->index(['gift_certificate_id', 'id'], 'gc_tx_certificate_index');
            $table->index(['kind', 'created_at'], 'gc_tx_kind_index');
            $table->index(['user_id', 'created_at'], 'gc_tx_user_index');
        });

        DB::table('document_sequences')->insert(['type' => 'gift_certificate', 'last_number' => 0]);
    }

    public function down(): void
    {
        DB::table('document_sequences')->where('type', 'gift_certificate')->delete();

        Schema::dropIfExists('gift_certificate_transactions');
        Schema::dropIfExists('gift_certificates');
        Schema::dropIfExists('gift_certificate_batches');
    }
};
