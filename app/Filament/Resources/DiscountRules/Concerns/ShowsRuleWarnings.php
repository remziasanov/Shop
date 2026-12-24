<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Concerns;

use App\Models\DiscountRule;
use App\Services\Discounts\DiscountRuleSaver;
use Filament\Notifications\Notification;

/** DS-23: the warnings that do not stop the save. */
trait ShowsRuleWarnings
{
    private function showWarnings(DiscountRule $rule): void
    {
        foreach (app(DiscountRuleSaver::class)->warnings($rule) as $warning) {
            Notification::make()->warning()->title($warning)->persistent()->send();
        }
    }
}
