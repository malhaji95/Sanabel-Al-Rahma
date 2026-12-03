<?php

namespace App\Policies;

use App\Models\FeeRule;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-346 — a rate and a fee are reference data, so they are read and written by
 * the same key that opens every other reference screen.
 */
class FeeRulePolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'edit_config');
    }

    public function view(User $user, FeeRule $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'edit_config');
    }

    public function update(User $user, FeeRule $model): bool
    {
        return $this->canWrite($user, 'edit_config');
    }

    /** Nothing is hard-deleted (rule 3). */
    public function delete(User $user, FeeRule $model): bool
    {
        return $this->canWrite($user, 'edit_config');
    }

    public function forceDelete(User $user, FeeRule $model): bool
    {
        return false;
    }
}
