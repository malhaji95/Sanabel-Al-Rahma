<?php

namespace App\Policies;

use App\Models\ExceptionalAccess;
use App\Models\Scopes\RegionScope;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-423 — the exceptions report. Read by the accounts that read the audit
 * log (AuditLogPolicy), and by whoever records the reviews in it.
 *
 * Reviewing is a write. The oversight committee reads the report and signs
 * nothing in it: hard rule 1 holds for this key as for every other.
 */
class ExceptionalAccessPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->canWrite($user, 'manage_users')
            || $user->isAdmin()
            || $user->hasRole('council', 'board_director', 'oversight_director')
            // T-473 — the chairman's deputy reads what the chairman reads; a
            // review stays `review_exception`, his only under a delegation.
            || $user->hasRole('deputy_board_director')
            // T-432 — «مراقبة الوصول للبيانات ومتابعة مخالفات الخصوصية».
            // Read only: the role is read-only, so a review stays out of reach.
            || $user->hasRole('data_protection_officer')
            // T-429 — the report is not region-scoped, so a key handed to a
            // region-limited role must not open the whole association's list.
            || (! RegionScope::limits($user) && $this->canWrite($user, 'review_exception'));
    }

    public function view(User $user, ExceptionalAccess $access): bool
    {
        return $this->viewAny($user);
    }

    /** Ended, unread, and not by the hand that held it or gave it. */
    public function review(User $user, ExceptionalAccess $access): bool
    {
        return $this->canWrite($user, 'review_exception')
            && $access->hasEnded()
            && $access->reviewed_at === null
            && (int) $user->getKey() !== (int) $access->user_id
            && (int) $user->getKey() !== (int) $access->granted_by;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ExceptionalAccess $access): bool
    {
        return false;
    }

    public function delete(User $user, ExceptionalAccess $access): bool
    {
        return false;
    }

    public function forceDelete(User $user, ExceptionalAccess $access): bool
    {
        return false;
    }
}
