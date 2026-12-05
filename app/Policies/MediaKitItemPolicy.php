<?php

namespace App\Policies;

use App\Models\MediaKitItem;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-373 — who writes what the ambassadors share.
 *
 * `manage_campaigns`, the same key as the register of ambassadors itself
 * (T-363) and for the same reason: it is the fundraising desk's shelf, and a
 * second key for one desk is a second thing to remember to grant.
 */
class MediaKitItemPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'manage_campaigns');
    }

    public function view(User $user, MediaKitItem $item): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'manage_campaigns');
    }

    public function update(User $user, MediaKitItem $item): bool
    {
        return $this->canWrite($user, 'manage_campaigns');
    }

    /*
     | Rule 3 — nothing is hard-deleted. Unpublishing is how a post stops
     | being shared, and the post stays readable to whoever asks what was
     | shared last winter.
     */
    public function delete(User $user, MediaKitItem $item): bool
    {
        return false;
    }

    public function forceDelete(User $user, MediaKitItem $item): bool
    {
        return false;
    }
}
