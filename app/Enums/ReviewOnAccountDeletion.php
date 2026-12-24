<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RV-29: what happens to reviews when an account is deleted.
 */
enum ReviewOnAccountDeletion: string
{
    case Delete = 'delete';
    case Anonymize = 'anonymize';

    public function label(): string
    {
        return __('reviews.on_account_deletion.'.$this->value);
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
