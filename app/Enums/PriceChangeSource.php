<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Integrations\Api\ApiFeatures;

enum PriceChangeSource: string
{
    case Manual = 'manual';
    case Import = 'import';
    case Bulk = 'bulk';
    /** RC-07. */
    case Receiving = 'receiving';
    /** BN-18: the calculated price of a bundle. */
    case Bundle = 'bundle';
    /** API-08 (stage 36). */
    case Api = 'api';

    public function label(): string
    {
        return __('pricing.sources.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            // Offered once the API was switched on, so the filters look as before until then (NF-173).
            if ($case !== self::Api || app(ApiFeatures::class)->seen()) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
