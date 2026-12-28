<?php

declare(strict_types=1);

namespace App\Enums;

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

    /**
     * Stage 36: values no code writes yet. The part of the stage that starts writing a value removes it here, so the
     * filters of the admin look as before until then (NF-173).
     */
    private const NOT_WRITTEN_YET = [self::Api];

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
            if (! in_array($case, self::NOT_WRITTEN_YET, true)) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
