<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RV-11: why the automatic check sent a review to moderation (stored in `reviews.flags`).
 */
enum ReviewFlag: string
{
    case Link = 'link';
    case Phone = 'phone';
    case StopWord = 'stop_word';
    case Caps = 'caps';
    case Repeats = 'repeats';

    public function label(): string
    {
        return __('reviews.flags.'.$this->value);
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
