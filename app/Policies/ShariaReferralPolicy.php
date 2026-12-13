<?php

namespace App\Policies;

use App\Models\Scopes\RegionScope;
use App\Models\ShariaReferral;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-432 — who puts a question to the sharia committee, and who answers it.
 *
 * The answer is the committee's. The chairman and his deputy hold every key
 * through 'all', so the key alone would let them write it; the role is asked
 * as well, as BeneficiaryPolicy::FIELD_VERIFIERS asks it for the field step.
 */
class ShariaReferralPolicy
{
    use DeniesReadOnlyRoles;

    public const OPINION_ROLES = ['sharia_committee'];

    /** Not region-scoped, so a region-limited account does not open it. */
    public function viewAny(User $user): bool
    {
        return ! RegionScope::limits($user)
            && $this->opensScreen($user, 'refer_to_sharia', 'record_sharia_opinion');
    }

    public function view(User $user, ShariaReferral $referral): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return ! RegionScope::limits($user) && $this->canWrite($user, 'refer_to_sharia');
    }

    public function opine(User $user, ShariaReferral $referral): bool
    {
        return $this->canWrite($user, 'record_sharia_opinion')
            && $user->hasRole(...self::OPINION_ROLES)
            && $referral->status === 'open'
            && (int) $user->getKey() !== (int) $referral->referred_by;
    }

    /** The question is fixed once put; a correction is a new referral. */
    public function update(User $user, ShariaReferral $referral): bool
    {
        return false;
    }

    /** Nothing is withdrawn, and nothing is hard-deleted (rule 3). */
    public function delete(User $user, ShariaReferral $referral): bool
    {
        return false;
    }

    public function restore(User $user, ShariaReferral $referral): bool
    {
        return false;
    }

    public function forceDelete(User $user, ShariaReferral $referral): bool
    {
        return false;
    }
}
