<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Services\Access\ViewerContext;
use App\Settings\B2bSettings;
use App\Settings\GeneralSettings;

/**
 * QO-01: whether the current viewer has the quick order. A viewer without access is treated as if the function were off.
 */
final class QuickOrderAccess
{
    public function __construct(
        private readonly GeneralSettings $general,
        private readonly B2bSettings $settings,
        private readonly ViewerContext $viewer,
    ) {}

    public function allowed(): bool
    {
        // While the function is off the B2B settings are not even read (NF-176).
        if (! $this->general->quick_order_storefront || ! $this->settings->quick_order_enabled) {
            return false;
        }

        // A signed-in customer (or the staff preview of a group); everyone else is a guest.
        if ($this->viewer->customer() === null && $this->viewer->isGuest()) {
            return $this->settings->quick_order_guests;
        }

        $groups = array_map(intval(...), $this->settings->quick_order_groups);

        return $groups === [] || in_array((int) $this->viewer->group()->id, $groups, true);
    }

    public function inHeader(): bool
    {
        return $this->settings->quick_order_in_header && $this->allowed();
    }
}
