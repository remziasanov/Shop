<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IV-02: the state of a stocktake. `loading` covers the background snapshot and file, `posting` the chunked posting.
 */
enum StocktakeStatus: string
{
    case Draft = 'draft';
    case Loading = 'loading';
    case Posting = 'posting';
    case Posted = 'posted';

    public function label(): string
    {
        return __('stocktaking.status.'.$this->value);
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
