<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\MailingStatus;
use App\Models\Mailing;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Marketing\MarketingFeatures;

/**
 * ML-13: `mailings.view|create|update|delete` for drafts, `mailings.send` to start, pause, resume and cancel; nothing
 * while mailings are off. Only a draft is edited or deleted.
 */
class MailingPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->may($user, 'mailings.view');
    }

    public function view(User $user, Mailing $mailing): bool
    {
        return $this->may($user, 'mailings.view');
    }

    public function create(User $user): bool
    {
        return $this->may($user, 'mailings.create');
    }

    public function update(User $user, Mailing $mailing): bool
    {
        return $mailing->status === MailingStatus::Draft && $this->may($user, 'mailings.update');
    }

    public function delete(User $user, Mailing $mailing): bool
    {
        return $mailing->status === MailingStatus::Draft && $this->may($user, 'mailings.delete');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function send(User $user, Mailing $mailing): bool
    {
        return $this->may($user, 'mailings.send');
    }

    private function may(User $user, string $permission): bool
    {
        return app(MarketingFeatures::class)->isEnabled(Mailing::kind()) && $this->allows($user, $permission);
    }
}
