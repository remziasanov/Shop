<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\WebhookDelivery;
use App\Policies\Concerns\ChecksPermissions;

/**
 * WH-11: the journal is read with `webhooks.view`; the body of a message and sending it again need `webhooks.manage`.
 */
class WebhookDeliveryPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'webhooks.view');
    }

    public function view(User $user, WebhookDelivery $delivery): bool
    {
        return $this->allows($user, 'webhooks.view');
    }

    public function viewPayload(User $user, WebhookDelivery $delivery): bool
    {
        return $this->allows($user, 'webhooks.manage');
    }

    public function resend(User $user, WebhookDelivery $delivery): bool
    {
        return $this->allows($user, 'webhooks.manage');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, WebhookDelivery $delivery): bool
    {
        return false;
    }

    public function delete(User $user, WebhookDelivery $delivery): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
