<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Policies\Concerns\ChecksPermissions;

/**
 * WH-11: `webhooks.view` reads the list, `webhooks.manage` changes addresses and secrets.
 */
class WebhookEndpointPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'webhooks.view');
    }

    public function view(User $user, WebhookEndpoint $endpoint): bool
    {
        return $this->allows($user, 'webhooks.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'webhooks.manage');
    }

    public function update(User $user, WebhookEndpoint $endpoint): bool
    {
        return $this->allows($user, 'webhooks.manage');
    }

    public function delete(User $user, WebhookEndpoint $endpoint): bool
    {
        return $this->allows($user, 'webhooks.manage');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
