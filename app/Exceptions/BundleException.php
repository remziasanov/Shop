<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A bundle operation that is refused (BN-02…BN-08). `$row` is the index of the composition row the message belongs to.
 */
final class BundleException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $row = null, public readonly string $field = 'bundle_rows')
    {
        parent::__construct($message);
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    public static function of(string $key, array $replace = [], ?int $row = null, string $field = 'bundle_rows'): self
    {
        return new self(__('bundles.errors.'.$key, $replace), $row, $field);
    }
}
