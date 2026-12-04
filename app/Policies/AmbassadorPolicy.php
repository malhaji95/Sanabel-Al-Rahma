<?php

namespace App\Policies;

use App\Models\Ambassador;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-363 — who keeps the register of ambassadors.
 *
 * It follows `manage_campaigns`, which is the key the fundraising desk
 * already holds: an ambassador's whole function is bringing people to
 * campaigns and to the doors of giving, and a second key for the same desk is
 * a second thing to remember to grant. If the association would rather
 * another role held it, that is a row in the permission matrix and not a
 * change here.
 *
 * Nothing is deleted. An ambassador who stops is closed, which is a status
 * and a date and a name — and the donations they brought keep pointing at a
 * row that still exists.
 */
class AmbassadorPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'manage_campaigns');
    }

    public function view(User $user, Ambassador $ambassador): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'manage_campaigns');
    }

    public function update(User $user, Ambassador $ambassador): bool
    {
        return $this->canWrite($user, 'manage_campaigns') && $ambassador->status !== Ambassador::CLOSED;
    }

    /** Rule 3 — nothing is hard-deleted, and a closed ambassador is a record. */
    public function delete(User $user, Ambassador $ambassador): bool
    {
        return false;
    }

    public function forceDelete(User $user, Ambassador $ambassador): bool
    {
        return false;
    }
}
