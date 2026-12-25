<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

/** DL-04: one key of a service. The value is stored encrypted and is never sent back to the page (NF-131). */
final readonly class CredentialField
{
    public function __construct(
        public string $name,
        public string $label,
        public bool $required = true,
    ) {}
}
