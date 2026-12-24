<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A product photo could not be processed (AD-50, AD-53). The message is localized and safe to show.
 */
final class ImageProcessingException extends RuntimeException
{
    private const STORAGE_FAILED = 1;

    public static function notFound(): self
    {
        return new self(__('catalog.errors.image_not_found'));
    }

    public static function tooBig(int $maxMegabytes): self
    {
        return new self(__('catalog.errors.image_too_big', ['max' => $maxMegabytes]));
    }

    public static function tooManyPixels(): self
    {
        return new self(__('catalog.errors.image_too_many_pixels'));
    }

    /** RV-07: a review photo over its pixel limit, refused by its header. */
    public static function rejectedPixels(int $maxMegapixels): self
    {
        return new self(__('reviews.errors.photo_pixels', ['max' => $maxMegapixels]));
    }

    public static function unsupportedType(): self
    {
        return new self(__('catalog.errors.image_unsupported_type'));
    }

    public static function corrupt(?Throwable $previous = null): self
    {
        return new self(__('catalog.errors.image_corrupt'), 0, $previous);
    }

    public static function storageFailed(?Throwable $previous = null): self
    {
        return new self(__('catalog.errors.image_storage_failed'), self::STORAGE_FAILED, $previous);
    }

    /** The image itself is fine; writing it failed (disk full, quota), so a retry may succeed. */
    public function isStorageFailure(): bool
    {
        return $this->getCode() === self::STORAGE_FAILED;
    }

    public static function appIconUnsupportedType(): self
    {
        return new self(__('pwa.errors.icon_type'));
    }

    public static function appIconTooSmall(int $min): self
    {
        return new self(__('pwa.errors.icon_small', ['min' => $min]));
    }

    public static function appIconTooLarge(int $max): self
    {
        return new self(__('pwa.errors.icon_large', ['max' => $max]));
    }

    public static function appIconNotSquare(): self
    {
        return new self(__('pwa.errors.icon_square'));
    }

    public static function limitReached(int $max): self
    {
        return new self(__('catalog.errors.image_limit_reached', ['max' => $max]));
    }
}
