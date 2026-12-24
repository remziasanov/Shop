<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RV-02: who may leave a review.
 */
enum ReviewAuthorMode: string
{
    case Buyers = 'buyers';
    case Customers = 'customers';
    case VerifiedContact = 'verified_contact';

    public function label(): string
    {
        return __('reviews.author_mode.'.$this->value);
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
