<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A warehouse operation was refused (SJ-11, RC-08, RT-09); the message is a Russian text safe to show to the staff.
 */
final class StockOperationException extends SalesException
{
    /**
     * @param  array<string, int>  $shortages  name of the unit => available quantity
     */
    public function __construct(string $message, public readonly array $shortages = [])
    {
        parent::__construct($message);
    }

    public static function untracked(string $name): self
    {
        return new self(__('warehouse.errors.untracked', ['name' => $name]));
    }

    public static function negative(string $name, int $stock): self
    {
        return new self(__('warehouse.errors.negative', ['name' => $name, 'stock' => $stock]));
    }

    public static function bundle(): self
    {
        return new self(__('bundles.errors.no_stock'));
    }

    public static function card(): self
    {
        return new self(__('warehouse.errors.card'));
    }

    /**
     * @param  array<string, int>  $shortages
     */
    public static function shortage(array $shortages): self
    {
        $items = [];

        foreach ($shortages as $name => $available) {
            $items[] = __('warehouse.errors.shortage_item', ['name' => $name, 'available' => $available]);
        }

        return new self(__('warehouse.errors.shortage', ['items' => implode('; ', $items)]), $shortages);
    }
}
