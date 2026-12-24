<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Models\Review;

/**
 * RV-17: what the reviews block shows to this visitor.
 */
final readonly class ReviewViewerState
{
    /** Nothing: a staff member, a preview, a closed age level. */
    public const NONE = 'none';

    public const FORM = 'form';

    public const GUEST_FORM = 'guest_form';

    public const LOGIN = 'login';

    public const OWN = 'own';

    public const NEED_PURCHASE = 'need_purchase';

    public const NEED_PHONE = 'need_phone';

    public function __construct(public string $kind, public ?Review $review = null, public bool $canEdit = false) {}

    public function mayCreate(): bool
    {
        return $this->kind === self::FORM || $this->kind === self::GUEST_FORM;
    }
}
