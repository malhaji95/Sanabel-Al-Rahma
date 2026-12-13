<?php

namespace App\Policies;

use App\Models\BehaviourAlert;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-437 — the unusual-behaviour alerts. Read by the overseers who read the
 * audit log, because that is what an alert is drawn from. Stopping the
 * account is the key that already switches an account off on the users
 * screen: manage_users, a write, so the read-only council reads and stops
 * nobody.
 */
class BehaviourAlertPolicy
{
    use DeniesReadOnlyRoles;

    /**
     * The overseers who read the audit log (AuditLogPolicy::viewAny), as the
     * plan for this item named them. The data protection officer is not
     * among them: T-432 gave that role the log and the exceptions report and
     * nothing else, and widening it is the association's call.
     */
    public function viewAny(User $user): bool
    {
        return $this->canWrite($user, 'manage_users')
            || $user->isAdmin()
            || $user->hasRole('council', 'board_director', 'oversight_director');
    }

    public function view(User $user, BehaviourAlert $alert): bool
    {
        return $this->viewAny($user);
    }

    public function suspend(User $user, BehaviourAlert $alert): bool
    {
        return $this->canWrite($user, 'manage_users')
            && (bool) $alert->user?->is_active
            && $alert->suspended_at === null;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, BehaviourAlert $alert): bool
    {
        return false;
    }

    public function delete(User $user, BehaviourAlert $alert): bool
    {
        return false;
    }

    public function forceDelete(User $user, BehaviourAlert $alert): bool
    {
        return false;
    }
}
