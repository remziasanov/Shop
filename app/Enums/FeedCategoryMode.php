<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Which categories go into the feed (FD-02).
 */
enum FeedCategoryMode: string
{
    case All = 'all';
    case Only = 'only';
    case Except = 'except';

    public function label(): string
    {
        return __('feed.category_modes.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
