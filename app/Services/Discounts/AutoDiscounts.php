<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountFloor;
use App\Enums\OrderChannel;
use App\Settings\DiscountSettings;

/**
 * The switch of the feature and the rules in force (DS-01): while it is off the repository is never called.
 */
final class AutoDiscounts
{
    public function __construct(
        private readonly DiscountSettings $settings,
        private readonly DiscountRuleRepository $repository,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->enabled;
    }

    /**
     * @return list<DiscountRuleData>
     */
    public function rules(): array
    {
        return $this->enabled() ? $this->repository->active() : [];
    }

    public function floor(): DiscountFloor
    {
        return $this->settings->floor;
    }

    public function context(?int $groupId, OrderChannel $channel, bool $ignoreGates = false): DiscountContext
    {
        return new DiscountContext($groupId, $channel, now(), $this->floor(), $ignoreGates);
    }
}
