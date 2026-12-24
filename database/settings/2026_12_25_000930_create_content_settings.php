<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-97 (D-234): «Настройки → Блог и подборки». The blog and collections are off after an update; the other values act
 * only once a feature is switched on. The FAQ markup is on, but without FAQ blocks it changes nothing.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'blog_enabled' => false,
        'blog_title' => 'Блог',
        'blog_intro' => null,
        'blog_per_page' => 12,
        'blog_show_date' => true,
        'blog_show_author' => false,
        'blog_default_author' => null,
        'blog_related_count' => 3,
        'blog_rss_enabled' => true,
        'blog_rss_count' => 20,
        'blog_rss_full_text' => false,
        'blog_meta_title' => null,
        'blog_meta_description' => null,
        'blog_in_llms' => true,
        'collections_enabled' => false,
        'collections_title' => 'Подборки',
        'collections_index_enabled' => true,
        'collections_index_min_products' => 1,
        'collections_meta_title' => null,
        'collections_meta_description' => null,
        'collections_in_llms' => true,
        'faq_json_ld' => true,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('content.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->delete('content.'.$name);
        }
    }
};
