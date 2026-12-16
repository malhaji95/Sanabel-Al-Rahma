<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Volunteer;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-487 — the volunteer directory (ت04, ت19).
 *
 * Opened by the path's two roles, «مسؤول البيانات», the operations officer
 * (read-only) and the overseers. Not by the delegate or the area supervisor:
 * «يُمنعان من تصفح دليل المتطوعين». Nothing is created, edited or deleted
 * here; the decisions are actions with their own keys.
 */
class VolunteerPolicy
{
    use DeniesReadOnlyRoles;

    public const KEYS = ['view_volunteers', 'manage_volunteering', 'decide_volunteering', 'review_volunteers', 'approve_volunteering'];

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, ...self::KEYS);
    }

    public function view(User $user, Volunteer $volunteer): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Volunteer $volunteer): bool
    {
        return false;
    }

    public function delete(User $user, Volunteer $volunteer): bool
    {
        return false;
    }

    public function restore(User $user, Volunteer $volunteer): bool
    {
        return false;
    }

    public function forceDelete(User $user, Volunteer $volunteer): bool
    {
        return false;
    }

    /** T-493 — «قبول ورفض المتطوعين … من اختصاص مسؤول المسار» (16 December). */
    public function decide(User $user, Volunteer $volunteer): bool
    {
        return $this->canWrite($user, 'decide_volunteering');
    }

    /** «مسؤول البيانات يراجع … المهارات والأدلة». */
    public function review(User $user, Volunteer $volunteer): bool
    {
        return $this->canWrite($user, 'review_volunteers');
    }

    /**
     * ت19 — «تظل هواتف المتطوعين محجوبة». Shown to whoever works the path,
     * never to an account that only oversees it.
     *
     * T-493 — the path's manager kept it when his decisions became
     * approvals: he answers for the path, which an outside overseer does not.
     */
    public function seePhone(User $user, Volunteer $volunteer): bool
    {
        foreach (['manage_volunteering', 'decide_volunteering', 'review_volunteers', 'approve_volunteering'] as $key) {
            if ($this->canWrite($user, $key)) {
                return true;
            }
        }

        return false;
    }
}
