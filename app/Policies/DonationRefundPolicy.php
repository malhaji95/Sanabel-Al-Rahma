<?php

namespace App\Policies;

use App\Models\DonationRefund;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-434 — the three hands of a refund, on the keys the payment path already
 * uses: whoever verifies money prepares, whoever approves a payment reviews,
 * whoever executes a payment sends it. No hand does two of the three; the
 * database says so too.
 */
class DonationRefundPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->canRead($user, 'verify_payment')
            || $this->canRead($user, 'approve_disbursement')
            || $this->canRead($user, 'execute_disbursement')
            || $this->oversees($user);
    }

    public function view(User $user, DonationRefund $refund): bool
    {
        return $this->viewAny($user);
    }

    /** Prepared from the donation's own row, never created here. */
    public function create(User $user): bool
    {
        return false;
    }

    public function prepare(User $user): bool
    {
        return $this->canWrite($user, 'verify_payment');
    }

    public function approve(User $user, DonationRefund $refund): bool
    {
        return $this->canWrite($user, 'approve_disbursement')
            && $refund->status === 'prepared'
            && (int) $user->getKey() !== (int) $refund->prepared_by;
    }

    public function reject(User $user, DonationRefund $refund): bool
    {
        return $this->approve($user, $refund);
    }

    public function execute(User $user, DonationRefund $refund): bool
    {
        return $this->canWrite($user, 'execute_disbursement')
            && $refund->status === 'approved'
            && ! in_array((int) $user->getKey(), [(int) $refund->prepared_by, (int) $refund->reviewed_by], true);
    }

    public function update(User $user, DonationRefund $refund): bool
    {
        return false;
    }

    public function delete(User $user, DonationRefund $refund): bool
    {
        return false;
    }

    public function forceDelete(User $user, DonationRefund $refund): bool
    {
        return false;
    }
}
