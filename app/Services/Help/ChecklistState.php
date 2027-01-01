<?php

declare(strict_types=1);

namespace App\Services\Help;

/**
 * What the «Запуск магазина» widget shows to one staff member.
 */
final readonly class ChecklistState
{
    /**
     * @param  list<array{step: SetupStep, done: bool}>  $steps
     */
    public function __construct(public array $steps) {}

    public function total(): int
    {
        return count($this->steps);
    }

    public function done(): int
    {
        return count(array_filter($this->steps, fn (array $row): bool => $row['done']));
    }
}
