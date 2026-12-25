<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/** SH-08: the bytes of a label; the caller checks that they are a PDF of at most 5 MB. */
final readonly class LabelFile
{
    public function __construct(public string $content) {}
}
