<?php

namespace App\Policies;

use App\Models\AmbassadorPointCorrection;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-488 — the three hands of V4.1 §13, each with its own key: the request
 * (`manage_campaigns`), the check (`verify_payment`) and the decision
 * (`approve_ambassador_correction`). The overseers read; the council writes
 * nothing.
 */
class AmbassadorPointCorrectionPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'manage_campaigns', 'verify_payment', 'approve_ambassador_correction');
    }

    public function view(User $user, AmbassadorPointCorrection $correction): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'manage_campaigns');
    }

    public function verify(User $user, AmbassadorPointCorrection $correction): bool
    {
        return $correction->status === 'requested'
            && (int) $correction->requested_by !== (int) $user->getKey()
            && $this->canWrite($user, 'verify_payment');
    }

    public function decide(User $user, AmbassadorPointCorrection $correction): bool
    {
        return $correction->status === 'verified'
            && ! in_array((int) $user->getKey(), [(int) $correction->requested_by, (int) $correction->verified_by], true)
            && $this->canWrite($user, 'approve_ambassador_correction');
    }

    public function update(User $user, AmbassadorPointCorrection $correction): bool
    {
        return false;
    }

    public function delete(User $user, AmbassadorPointCorrection $correction): bool
    {
        return false;
    }

    public function forceDelete(User $user, AmbassadorPointCorrection $correction): bool
    {
        return false;
    }
}
