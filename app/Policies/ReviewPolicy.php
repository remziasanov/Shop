<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Review;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * NF-90: the rights of reviews. Staff never create or edit a review (RV-13).
 */
class ReviewPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'reviews.view');
    }

    public function view(User $user, Review $review): bool
    {
        return $this->allows($user, 'reviews.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Review $review): bool
    {
        return false;
    }

    public function moderate(User $user, Review $review): bool
    {
        return $this->allows($user, 'reviews.moderate');
    }

    public function reply(User $user, Review $review): bool
    {
        return $this->allows($user, 'reviews.reply');
    }

    public function delete(User $user, Review $review): bool
    {
        return $this->allows($user, 'reviews.delete');
    }

    public function export(User $user): bool
    {
        return $this->allows($user, 'reviews.export');
    }
}
