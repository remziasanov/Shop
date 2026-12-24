<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Блог и подборки» (NF-97, D-234, D-260). Both features are off after an update; while a main switch is
 * off nothing else of that feature acts. Page blocks have no switch.
 */
class ContentSettings extends Settings
{
    /** BL-01. */
    public bool $blog_enabled;

    /** BL-08: title of the section («Блог», «Новости», …). */
    public string $blog_title;

    /** BL-08: plain text above the list. */
    public ?string $blog_intro;

    /** BL-09: 6–48. */
    public int $blog_per_page;

    /** BL-06. */
    public bool $blog_show_date;

    public bool $blog_show_author;

    public ?string $blog_default_author;

    /** BL-11: «Читайте также», 0 = the block is off. */
    public int $blog_related_count;

    /** BL-20. */
    public bool $blog_rss_enabled;

    /** BL-20: 5–50. */
    public int $blog_rss_count;

    public bool $blog_rss_full_text;

    /** BL-16. */
    public ?string $blog_meta_title;

    public ?string $blog_meta_description;

    /** BL-21. */
    public bool $blog_in_llms;

    /** CL-01. */
    public bool $collections_enabled;

    /** CL-15: title of the list. */
    public string $collections_title;

    /** CL-15: the /collections page. */
    public bool $collections_index_enabled;

    /** CL-19: fewer products for a guest = noindex. */
    public int $collections_index_min_products;

    public ?string $collections_meta_title;

    public ?string $collections_meta_description;

    /** CL-22. */
    public bool $collections_in_llms;

    /** PB-14: FAQPage markup of the «Вопросы и ответы» blocks. */
    public bool $faq_json_ld;

    public static function group(): string
    {
        return 'content';
    }
}
