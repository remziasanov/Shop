<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\PromoType;
use App\Models\PromoCode;
use App\Support\Money;

/**
 * The code, the size of the discount and its term as a message shows them.
 */
final class PromoDescription
{
    /**
     * @return array{code: string, discount: string, until: string}
     */
    public static function of(PromoCode $code): array
    {
        $discount = match ($code->type) {
            PromoType::Percent => rtrim(rtrim((string) $code->value, '0'), '.').'%',
            PromoType::Fixed => Money::format(Money::fromRubles((string) $code->value)),
            PromoType::FreeDelivery => $code->type->label(),
        };

        return [
            'code' => $code->code,
            'discount' => $discount,
            'until' => $code->ends_at === null ? __('mail_templates.no_term') : $code->ends_at->format('d.m.Y'),
        ];
    }
}
