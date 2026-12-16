<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VolunteerOpportunity;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-489 — opportunities (ت04, ت18): the officer drafts and edits a draft,
 * closes and cancels; the manager publishes and decides the applications.
 * Opened by the same accounts as the volunteer directory.
 *
 * T-493 — 16 December: the officer decides the applications as well, and
 * the manager approves the publishing, never of a draft of his own, and
 * closes or cancels a published opportunity, never one he drafted (ت04,
 * ت31); a draft is still the officer's to cancel.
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
        return $this->approves($user, $opportunity);
    }

    /** Record the hours: the day-to-day. */
    public function manage(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $this->canWrite($user, 'manage_volunteering');
    }

    /**
     * T-493 — ت04: the manager «يقرر … الإلغاء التشغيلي ضمن تفويضه، ويعتمد
     * الإغلاق», and ت31 «بشرط عدم كونه منشئ طلب الإغلاق». A published
     * opportunity is closed by an approver who did not draft it.
     */
    public function close(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $opportunity->status === 'published' && $this->approves($user, $opportunity);
    }

    /** A draft is the officer's to drop; a published one is the approver's, as closing. */
    public function cancel(User $user, VolunteerOpportunity $opportunity): bool
    {
        return match ($opportunity->status) {
            'draft' => $this->canWrite($user, 'manage_volunteering'),
            'published' => $this->approves($user, $opportunity),
            default => false,
        };
    }

    /** Accept or refuse an application. */
    public function decide(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $this->canWrite($user, 'decide_volunteering');
    }

    private function approves(User $user, VolunteerOpportunity $opportunity): bool
    {
        return $opportunity->created_by !== $user->getKey()
            && $this->canWrite($user, 'approve_volunteering');
    }
}
