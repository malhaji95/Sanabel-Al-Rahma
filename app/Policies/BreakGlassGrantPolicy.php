<?php

namespace App\Policies;

use App\Models\BreakGlassGrant;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-356 — who may open a grant, and who may read the record of them.
 *
 * Opening one is not an ordinary configuration change, so it does not follow
 * `edit_config`: the technical account holds that key and decides nothing by
 * design (T-105). It follows the roles the association names on the settings
 * screen, and while they have named none, nobody opens anything.
 *
 * Reading is wider on purpose. A record of exceptional permissions that only
 * the people who grant them can read is not a record, it is a drawer.
 */
class BreakGlassGrantPolicy
{
    use DeniesReadOnlyRoles;

    /**
     * Oversight reads it, and so does whoever may open one.
     *
     * Not every holder of `view_reports`: that key opens a report about the
     * work, and an area supervisor holds it to read their own region's. This
     * is a governance record about the people who hold keys, and a working
     * role is shown what it works in.
     */
    public function viewAny(User $user): bool
    {
        return $this->oversees($user) || BreakGlassGrant::mayGrant($user);
    }

    public function view(User $user, BreakGlassGrant $grant): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return BreakGlassGrant::mayGrant($user);
    }

    /**
     * A grant is never edited. What was open, for whom, and why is the record
     * itself; changing it afterwards is changing the record. It is closed
     * early instead, which is its own column and its own row in the log.
     */
    public function update(User $user, BreakGlassGrant $grant): bool
    {
        return false;
    }

    public function revoke(User $user, BreakGlassGrant $grant): bool
    {
        return BreakGlassGrant::mayGrant($user) && $grant->isOpen();
    }

    /** Rule 3 — nothing is hard-deleted, and this least of all. */
    public function delete(User $user, BreakGlassGrant $grant): bool
    {
        return false;
    }

    public function forceDelete(User $user, BreakGlassGrant $grant): bool
    {
        return false;
    }
}
