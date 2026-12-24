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
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
