<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ApiRequest;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * API-13: the request journal is read only, with `api_tokens.view`.
 */
class ApiRequestPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'api_tokens.view');
    }

    public function view(User $user, ApiRequest $request): bool
    {
        return $this->allows($user, 'api_tokens.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ApiRequest $request): bool
    {
        return false;
    }

    public function delete(User $user, ApiRequest $request): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
