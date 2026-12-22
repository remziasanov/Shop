<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the feed does with 18+ products (FD-02, FD-07).
 */
enum FeedAdultMode: string
{
    case Skip = 'skip';
    case Mark = 'mark';

    public function label(): string
    {
        return __('feed.adult_modes.'.$this->value);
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
