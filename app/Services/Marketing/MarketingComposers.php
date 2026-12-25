<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageKind;
use App\Services\Marketing\Contracts\MarketingComposer;

/**
 * The composers of the message kinds; a singleton.
 */
final class MarketingComposers
{
    /** @var list<MarketingComposer> */
    private array $composers = [];

    public function register(MarketingComposer $composer): void
    {
        $this->composers[] = $composer;
    }

    public function for(MarketingMessageKind $kind): ?MarketingComposer
    {
        foreach (array_reverse($this->composers) as $composer) {
            if ($composer->supports($kind)) {
                return $composer;
            }
        }

        return null;
    }
}
