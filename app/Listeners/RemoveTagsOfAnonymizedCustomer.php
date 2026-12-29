<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\CustomerAnonymizing;
use App\Services\Tags\Tags;

/**
 * AR-02, CA-17: anonymizing a customer removes their tags, whatever the switch says. Not queued.
 */
final class RemoveTagsOfAnonymizedCustomer
{
    public function __construct(private readonly Tags $tags) {}

    public function onAnonymizing(CustomerAnonymizing $event): void
    {
        $this->tags->forgetCustomer($event->customer->id);
    }
}
