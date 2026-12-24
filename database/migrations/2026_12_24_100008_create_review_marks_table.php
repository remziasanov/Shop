<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RV-09: what stays of a moderation decision when the author deletes the review: the product and the author key, and
 * whether the single resubmission is used. No text, name or contact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_marks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('author_key', 80);
            $table->boolean('resubmission_used')->default(false);
            $table->dateTime('created_at');

            $table->unique(['product_id', 'author_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_marks');
    }
};
