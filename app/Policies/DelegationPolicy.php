<?php

namespace App\Policies;

use App\Models\Delegation;
use App\Models\User;

/**
 * T-473 — the chairman gives a delegation and ends it; his deputy reads them,
 * as he reads what the chairman reads. Nobody else is a party to it, and the
 * audit log is where the oversight bodies read it (Auditable).
 */
class DelegationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Delegation::GRANTOR_ROLE, Delegation::HOLDER_ROLE);
    }

    public function view(User $user, Delegation $delegation): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->hasRole(Delegation::GRANTOR_ROLE);
    }

    /** Ended early, never rewritten: what was given is the record. */
    public function update(User $user, Delegation $delegation): bool
    {
        return false;
    }

    public function revoke(User $user, Delegation $delegation): bool
    {
        return $this->create($user)
            && $delegation->revoked_at === null
            && $delegation->expires_at->isFuture();
    }

    /** Rule 3 — nothing is hard-deleted. */
    public function delete(User $user, Delegation $delegation): bool
    {
        return false;
    }

    public function forceDelete(User $user, Delegation $delegation): bool
    {
        return false;
    }
}
