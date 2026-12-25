<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RC-02, RT-03: the state of a receipt or of a return. A posted document is never edited.
 */
enum StockDocumentStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('warehouse.document_status.'.$this->value);
    }

    /** Badge colour of the admin panel. */
    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Posted => 'success',
            self::Cancelled => 'danger',
        };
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
