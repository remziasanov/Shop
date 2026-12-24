<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SJ-02, SJ-09 (D-274, D-275): the append-only journal of stock changes. It is written by StockService only and starts
 * with the first operation after the update: no rows are made for the stock that already existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('variant_id')->nullable();
            // A row of a variant stays one after the variant is force-deleted and `variant_id` becomes null.
            $table->boolean('is_variant_row')->default(false);
            $table->string('sku', 100);
            $table->string('variant_label', 150)->nullable();
            $table->string('reason', 24);
            $table->integer('stock_before')->nullable();
            $table->integer('stock_after')->nullable();
            $table->integer('reserved_before')->default(0);
            $table->integer('reserved_after')->default(0);
            $table->integer('stock_delta')->default(0);
            $table->integer('reserved_delta')->default(0);
            $table->string('source_type', 16)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_number', 32)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor', 16);
            $table->string('comment', 255)->nullable();
            $table->dateTime('created_at');

            $table->index(['product_id', 'id']);
            $table->index(['variant_id', 'id']);
            $table->index(['created_at', 'id']);
            $table->index(['reason', 'created_at']);
            $table->index(['source_type', 'source_id']);
            $table->index(['user_id', 'created_at']);
            // SJ-13: search by the start of the article and by the document number.
            $table->index(['sku', 'id']);
            $table->index(['source_number', 'id']);

            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
            $table->foreign('variant_id')->references('id')->on('product_variants')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
