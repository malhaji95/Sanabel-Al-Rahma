<?php

namespace App\Policies;

use App\Models\OfficialHoliday;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-358 — ت-٤: the calendar is a decision the association owns, like the
 * weekend beside it, so it is read and written by the key that opens every
 * other reference screen.
 */
class OfficialHolidayPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'edit_config');
    }

    public function view(User $user, OfficialHoliday $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'edit_config');
    }

    public function update(User $user, OfficialHoliday $model): bool
    {
        return $this->canWrite($user, 'edit_config');
    }

    /** Rule 3 — archived, never erased. */
    public function delete(User $user, OfficialHoliday $model): bool
    {
        return $this->canWrite($user, 'edit_config');
    }

    public function forceDelete(User $user, OfficialHoliday $model): bool
    {
        return false;
    }
}
