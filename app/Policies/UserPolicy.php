<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

class UserPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        // Not a report: a delegate holding view_reports could list every
        // account in the system, with its email and role.
        // T-472 — and the hands that stop an account and start it again:
        // the executive director and his deputy hold no manage_users, and
        // read the list to stop one from it. Reading only; editing stays
        // with manage_users.
        return $this->canWrite($user, 'manage_users') || $user->hasRole('council')
            || $this->canWrite($user, 'suspend_account')
            || $this->canWrite($user, 'reactivate_account')
            // T-473 — the chairman's deputy reads what the chairman reads;
            // changing an account stays `manage_users`, his only under a
            // delegation.
            || $user->hasRole('deputy_board_director');
    }

    public function view(User $user, User $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'manage_users');
    }

    public function update(User $user, User $model): bool
    {
        return $this->canWrite($user, 'manage_users');
    }

    /** Nothing is hard-deleted (rule 3). */
    public function delete(User $user, User $model): bool
    {
        return $this->canWrite($user, 'manage_users');
    }

    public function forceDelete(User $user, User $model): bool
    {
        return false;
    }
}
