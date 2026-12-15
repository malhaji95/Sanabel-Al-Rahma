<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VolunteerOpportunity;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-489 — opportunities (ت04, ت18): the officer drafts and edits a draft,
 * closes and cancels; the manager publishes and decides the applications.
 * Opened by the same accounts as the volunteer directory.
 */
class VolunteerOpportunityPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, ...VolunteerPolicy::KEYS);
    }

    public function view(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'manage_volunteering');
    }

    /** A draft only: what was published is what volunteers applied to. */
    public function update(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $opportunity->status === 'draft' && $this->canWrite($user, 'manage_volunteering');
    }

    public function delete(User $user, VolunteerOpportunity $opportunity): bool
    {
        return false;
    }

    public function restore(User $user, VolunteerOpportunity $opportunity): bool
    {
        return false;
    }

    public function forceDelete(User $user, VolunteerOpportunity $opportunity): bool
    {
        return false;
    }

    public function publish(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $this->canWrite($user, 'decide_volunteering');
    }

    /** Close, cancel, record the hours. */
    public function manage(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $this->canWrite($user, 'manage_volunteering');
    }

    /** Accept or refuse an application. */
    public function decide(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $this->canWrite($user, 'decide_volunteering');
    }
}
