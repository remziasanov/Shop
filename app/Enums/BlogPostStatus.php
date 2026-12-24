<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * State of a blog article (BL-03). A published article with a future date is «scheduled»; that is not stored.
 */
enum BlogPostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    public function label(): string
    {
        return __('blocks.enums.blog_post_status.'.$this->value);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
