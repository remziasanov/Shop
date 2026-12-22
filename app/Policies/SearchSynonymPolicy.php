<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SearchSynonym;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

/**
 * Synonym groups map to the `search_synonyms.*` permissions (NF-65).
 */
class SearchSynonymPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'search_synonyms.view');
    }

    public function view(User $user, SearchSynonym $record): bool
    {
        return $this->allows($user, 'search_synonyms.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'search_synonyms.create');
    }

    public function update(User $user, SearchSynonym $record): bool
    {
        return $this->allows($user, 'search_synonyms.update');
    }

    public function delete(User $user, SearchSynonym $record): bool
    {
        return $this->allows($user, 'search_synonyms.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, 'search_synonyms.delete');
    }
}
