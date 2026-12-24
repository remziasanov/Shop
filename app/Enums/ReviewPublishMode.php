<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RV-10: when a new review is shown.
 */
enum ReviewPublishMode: string
{
    case Moderated = 'moderated';
    case Instant = 'instant';

    public function label(): string
    {
        return __('reviews.publish_mode.'.$this->value);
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
