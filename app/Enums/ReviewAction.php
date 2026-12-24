<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RV-13: the actions written to `review_events`.
 */
enum ReviewAction: string
{
    case Created = 'created';
    case Edited = 'edited';
    case Published = 'published';
    case Rejected = 'rejected';
    case Hidden = 'hidden';
    case Restored = 'restored';
    case Replied = 'replied';
    case ReplyRemoved = 'reply_removed';
    case PhotoRemoved = 'photo_removed';

    public function label(): string
    {
        return __('reviews.actions.'.$this->value);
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
