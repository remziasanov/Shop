<?php

declare(strict_types=1);

namespace App\Enums;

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

    /**
     * Stage 36: values no code writes yet. The part of the stage that starts writing a value removes it here, so the
     * filters of the admin look as before until then (NF-173).
     */
    private const NOT_WRITTEN_YET = [self::Api];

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
            if (! in_array($case, self::NOT_WRITTEN_YET, true)) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
