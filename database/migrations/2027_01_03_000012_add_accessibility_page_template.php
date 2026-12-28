<?php

declare(strict_types=1);

use App\Services\Content\DefaultPageTemplates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AX-19: the draft page «Доступность сайта»; idempotent by slug, never published by the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        $page = DefaultPageTemplates::accessibility();
        $now = now();

        DB::table('pages')->insertOrIgnore([
            'title' => $page['title'],
            'slug' => $page['slug'],
            'content' => $page['content'],
            'is_active' => false,
            'meta_title' => null,
            'meta_description' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $page = DefaultPageTemplates::accessibility();

        // Only the untouched draft is removed.
        DB::table('pages')->where('slug', $page['slug'])->where('content', $page['content'])->where('is_active', false)->delete();
    }
};
