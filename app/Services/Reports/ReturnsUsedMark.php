<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Settings\WarehouseSettings;

/**
 * RT-16: whether a return was ever posted, read from the stored settings row and never from the settings cache: a request
 * that read before the first posting committed may leave the old empty value in the cache for good.
 *
 * Bound as scoped: one read per request or job.
 */
final class ReturnsUsedMark
{
    private ?bool $used = null;

    public function used(): bool
    {
        return $this->used ?? $this->read();
    }

    /** A fresh read, for every recount of a day. */
    public function read(): bool
    {
        return $this->used = app(WarehouseSettings::class)->getRepository()
            ->getPropertyPayload(WarehouseSettings::group(), 'returns_used_at') !== null;
    }

    /** After the posting that sets the mark has committed. */
    public function forget(): void
    {
        $this->used = null;
    }
}
