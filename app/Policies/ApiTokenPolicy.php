<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ApiToken;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * API-13: `api_tokens.view` reads the list, `api_tokens.manage` creates, changes and revokes. Tokens are never deleted.
 */
class ApiTokenPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'api_tokens.view');
    }

    public function view(User $user, ApiToken $token): bool
    {
        return $this->allows($user, 'api_tokens.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'api_tokens.manage');
    }

    public function update(User $user, ApiToken $token): bool
    {
        return $this->allows($user, 'api_tokens.manage') && $token->revoked_at === null;
    }

    public function revoke(User $user, ApiToken $token): bool
    {
        return $this->allows($user, 'api_tokens.manage') && $token->revoked_at === null;
    }

    public function delete(User $user, ApiToken $token): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
