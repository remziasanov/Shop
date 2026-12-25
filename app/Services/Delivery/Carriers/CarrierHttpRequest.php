<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

/** One HTTPS request of a driver. The host must be in {@see CarrierDriver::hosts()}; redirects are never followed. */
final readonly class CarrierHttpRequest
{
    /**
     * @param  'GET'|'POST'|'DELETE'|'PUT'|'PATCH'  $method
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $query
     * @param  array<mixed>|null  $json
     * @param  array<string, scalar>|null  $form
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public array $query = [],
        public ?array $json = null,
        public ?array $form = null,
    ) {}
}
