<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CustomerCompany;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Settings\B2bSettings;

/**
 * CO-09: «Компании» needs `companies.view` / `companies.update`; the section stays once companies were switched on
 * (NF-173). Companies are made by customers, so staff do not create or delete them.
 */
class CustomerCompanyPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return app(B2bSettings::class)->companies_seen && $this->allows($user, 'companies.view');
    }

    public function view(User $user, CustomerCompany $company): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, CustomerCompany $company): bool
    {
        return app(B2bSettings::class)->companies_seen && $this->allows($user, 'companies.update');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, CustomerCompany $company): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
