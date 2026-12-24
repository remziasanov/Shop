<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RC-02, RC-03, IV-02, IV-03 (NF-112): document counters, receipts and stocktakes. The counters are seeded here, as
 * the request counters are (D-053), so numbering is a plain locking read and update.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 16)->unique();
            $table->unsignedInteger('last_number')->default(0);
        });

        DB::table('document_sequences')->insert(array_map(
            fn (string $type): array => ['type' => $type, 'last_number' => 0],
            ['receipt', 'stocktake', 'return'],
        ));

        Schema::create('stock_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 20)->unique();
            $table->string('status', 16)->default('draft');
            $table->string('supplier', 150)->nullable();
            $table->string('supplier_doc_number', 60)->nullable();
            $table->date('supplier_doc_date')->nullable();
            $table->string('comment', 500)->nullable();
            $table->boolean('update_costs')->default(false);
            $table->boolean('start_tracking')->default(false);
            $table->unsignedInteger('items_count')->default(0);
            $table->unsignedInteger('units_count')->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('stock_receipt_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('receipt_id')->constrained('stock_receipts')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('sku', 100);
            $table->string('name', 500);
            $table->string('variant_label', 150)->nullable();
            $table->unsignedInteger('qty');
            $table->decimal('price', 12, 2)->nullable();
            $table->decimal('total', 12, 2)->default(0);
            // RC-06, RC-08: what posting did, so cancelling can undo exactly that.
            $table->unsignedInteger('applied_qty')->nullable();
            $table->decimal('prev_cost_price', 12, 2)->nullable();
            $table->decimal('new_cost_price', 12, 2)->nullable();
            $table->unsignedInteger('position')->default(0);
        });

        Schema::create('stocktakes', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 20)->unique();
            $table->string('status', 16)->default('draft');
            $table->string('scope', 16)->default('all');
            $table->json('category_ids')->nullable();
            $table->boolean('include_open_orders')->default(true);
            $table->boolean('hide_book_qty')->default(false);
            $table->string('uncounted', 8)->default('skip');
            $table->string('comment', 500)->nullable();
            $table->dateTime('snapshot_at')->nullable();
            $table->unsignedInteger('lines_total')->default(0);
            $table->unsignedInteger('lines_counted')->default(0);
            $table->unsignedInteger('lines_posted')->default(0);
            $table->string('file_path', 255)->nullable();
            $table->string('file_name', 255)->nullable();
            // Progress of the background steps (IV-04, IV-07, IV-10).
            $table->unsignedBigInteger('progress_cursor')->default(0);
            $table->unsignedInteger('progress_done')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->dateTime('progress_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('stocktake_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stocktake_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('sku', 100);
            $table->string('name', 500)->default('');
            $table->string('variant_label', 150)->nullable();
            $table->integer('book_qty')->nullable();
            $table->integer('in_orders_qty')->default(0);
            $table->unsignedBigInteger('journal_mark')->default(0);
            $table->unsignedInteger('counted_qty')->nullable();
            $table->integer('posted_delta')->nullable();
            $table->dateTime('posted_at')->nullable();
            $table->string('issue', 32)->nullable();

            // Uniqueness is the service's job: MySQL does not compare NULL variant ids.
            $table->index(['stocktake_id', 'product_id', 'variant_id'], 'stocktake_items_unit_index');
            $table->index(['stocktake_id', 'posted_at']);
        });
    }

    public function down(): void
    {
        foreach (['stocktake_items', 'stocktakes', 'stock_receipt_items', 'stock_receipts', 'document_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
