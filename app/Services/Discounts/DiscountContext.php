<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountFloor;
use App\Enums\OrderChannel;
use Carbon\CarbonInterface;

/**
 * Who buys, where and when. `ignoreGates` (DS-19, the order editor): the rules were already promised, so the period,
 * the group and the channel are not checked again.
 */
final readonly class DiscountContext
{
    public function __construct(
        public ?int $groupId,
        public OrderChannel $channel,
        public CarbonInterface $at,
        public DiscountFloor $floor = DiscountFloor::None,
        public bool $ignoreGates = false,
    ) {}
}
