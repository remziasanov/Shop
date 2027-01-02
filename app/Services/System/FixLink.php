<?php

declare(strict_types=1);

namespace App\Services\System;

use Closure;

/**
 * Where a check is fixed (HN-13). Everything is lazy: nothing is resolved until the row is rendered, and the link is
 * only shown to a staff member who may open the page (HN-09).
 */
final readonly class FixLink
{
    /**
     * @param  Closure(): string  $url
     * @param  Closure(): string  $label
     * @param  Closure(): bool  $allowed
     */
    public function __construct(
        private Closure $url,
        private Closure $label,
        private Closure $allowed,
    ) {}

    public function url(): string
    {
        return ($this->url)();
    }

    public function label(): string
    {
        return ($this->label)();
    }

    public function allowed(): bool
    {
        return ($this->allowed)();
    }
}
