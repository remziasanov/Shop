<?php

declare(strict_types=1);

namespace App\Services\Help;

use Closure;

/**
 * A condition of a function (HN-05, HN-06): the text is `help_features.needs.<key>`.
 */
final class FeatureDependency
{
    /**
     * @param  (Closure(): bool)|null  $check  settings only, no queries; null = the shop cannot check it
     * @param  bool  $blocking  the function does not act while the condition does not hold
     */
    public function __construct(
        public readonly string $key,
        private readonly ?Closure $check = null,
        public readonly bool $blocking = true,
    ) {}

    public function text(): string
    {
        return __('help_features.needs.'.$this->key);
    }

    /** A condition that cannot be checked counts as met. */
    public function met(): bool
    {
        return $this->check === null || ($this->check)();
    }

    public function checkable(): bool
    {
        return $this->check !== null;
    }
}
