<?php

declare(strict_types=1);

namespace App\Services\Automation;

use Closure;

/**
 * AR-06: marks the work a rule does, so that the changes it makes raise no rule events. Bound as scoped.
 */
final class AutomationContext
{
    private int $depth = 0;

    public function active(): bool
    {
        return $this->depth > 0;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function during(Closure $work): mixed
    {
        $this->depth++;

        try {
            return $work();
        } finally {
            $this->depth--;
        }
    }
}
