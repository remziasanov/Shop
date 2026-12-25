<?php

declare(strict_types=1);

namespace App\Services\Marketing\Contracts;

use App\Enums\MarketingMessageKind;
use App\Enums\MarketingSkipReason;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Services\Marketing\MarketingComposers;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\MarketingDeferred;

/**
 * Builds the message of one kind at send time (ML-06): checks the conditions of its kind and renders the content.
 * Implemented by the cart, chain and mailing features; registered in {@see MarketingComposers}.
 */
interface MarketingComposer
{
    public function supports(MarketingMessageKind $kind): bool;

    public function compose(MarketingMessage $message, Customer $customer): MarketingContent|MarketingSkipReason|MarketingDeferred;

    /**
     * The message will never be sent: release what was issued for it (a personal promo code).
     */
    public function abandon(MarketingMessage $message): void;
}
