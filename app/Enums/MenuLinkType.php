<?php

declare(strict_types=1);

namespace App\Enums;

use App\Settings\ContentSettings;

enum MenuLinkType: string
{
    case Category = 'category';
    case Page = 'page';
    case Url = 'url';
    case Blog = 'blog';
    case BlogRubric = 'blog_rubric';
    case Collection = 'collection';
    case Collections = 'collections';

    public function label(): string
    {
        return __('admin_content.menu.link_types.'.$this->value);
    }

    /**
     * The types a new item may be given: those of a switched-off feature are not offered (BL-13, CL-23). The current
     * type of an edited item stays in the list.
     *
     * @return array<string, string>
     */
    public static function options(?self $current = null): array
    {
        $content = app(ContentSettings::class);
        $options = [];

        foreach (self::cases() as $case) {
            $enabled = match ($case) {
                self::Blog, self::BlogRubric => $content->blog_enabled,
                self::Collection, self::Collections => $content->collections_enabled,
                default => true,
            };

            if ($enabled || $case === $current) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
