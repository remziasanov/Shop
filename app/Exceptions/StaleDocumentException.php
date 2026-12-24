<?php

declare(strict_types=1);

namespace App\Exceptions;

use Carbon\CarbonInterface;

/**
 * A warehouse document changed after the form was opened (RC-09): another staff member saved, posted or cancelled it.
 */
final class StaleDocumentException extends SalesException
{
    public function __construct(?string $userName, ?CarbonInterface $changedAt)
    {
        $time = $changedAt?->format('H:i') ?? '';

        parent::__construct(
            $userName !== null && $userName !== ''
                ? __('warehouse.errors.stale_by', ['name' => $userName, 'time' => $time])
                : __('warehouse.errors.stale', ['time' => $time]),
        );
    }
}
