<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Integrations\Api\ApiFeatures;

/**
 * SJ-02: the document a stock movement refers to (`stock_movements.source_type`).
 */
enum StockDocumentType: string
{
    case Order = 'order';
    case Receipt = 'receipt';
    case Stocktake = 'stocktake';
    case CustomerReturn = 'return';
    case Import = 'import';
    /** API-07 (stage 36): the document of a movement is the request of a token. */
    case Api = 'api';

    public function label(): string
    {
        return __('stock_journal.documents.'.$this->value);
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
