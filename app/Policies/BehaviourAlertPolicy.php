<?php

namespace App\Policies;

use App\Models\BehaviourAlert;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-437 — the unusual-behaviour alerts. Read by the overseers who read the
 * audit log, because that is what an alert is drawn from.
 *
 * T-450 — stopping the account is its own key, `suspend_account`, a write.
 * The read-only council reads and stops nobody, and nobody stops their own
 * account.
 *
 * T-472 — «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء والمدير
 * التنفيذي ونائبه فقط»: the chairman, the executive director and his deputy,
 * and no other role (PermissionService::ONLY_HELD_BY). The technical account
 * still reads the alerts; it starts a stopped account again
 * (`reactivate_account`) and stops none.
 * T-473 — the chairman's deputy reads the alerts; he stops nobody, since
 * suspend_account cannot be delegated to his role.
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
            || $this->canWrite($user, 'suspend_account')
            || $user->isAdmin()
            || $user->hasRole('council', 'board_director', 'oversight_director')
            // T-473 — the chairman's deputy reads what the chairman reads; the
            // stop stays `suspend_account`, his only under a delegation.
            || $user->hasRole('deputy_board_director');
    }

    public function view(User $user, BehaviourAlert $alert): bool
    {
        return $this->viewAny($user);
    }

    public function suspend(User $user, BehaviourAlert $alert): bool
    {
        return $this->canWrite($user, 'suspend_account')
            && (int) $alert->user_id !== (int) $user->getKey()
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
