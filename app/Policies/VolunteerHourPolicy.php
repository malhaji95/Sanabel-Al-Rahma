<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VolunteerHour;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/** T-489 — the hours queue (ت21): read by the path, reviewed by «مسؤول البيانات». */
class VolunteerHourPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, ...VolunteerPolicy::KEYS);
    }

    public function view(User $user, VolunteerHour $hours): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, VolunteerHour $hours): bool
    {
        return false;
    }

    public function delete(User $user, VolunteerHour $hours): bool
    {
        return false;
    }

    public function restore(User $user, VolunteerHour $hours): bool
    {
        return false;
    }

    public function forceDelete(User $user, VolunteerHour $hours): bool
    {
        return false;
    }

    public function review(User $user, VolunteerHour $hours): bool
    {
        return $this->canWrite($user, 'review_volunteers');
    }
}
