<?php

namespace App\Policies;

use App\Models\AmbassadorPoint;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-488 — the points ledger is read, never written, from a screen. The
 * engine writes it; a correction moves it by three hands; nobody edits it
 * (V4.1 §13 «لا تعديل مباشر أو حذف لسجل النقاط»).
 */
class AmbassadorPointPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'manage_campaigns', 'verify_payment', 'approve_ambassador_correction');
    }

    public function view(User $user, AmbassadorPoint $point): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AmbassadorPoint $point): bool
    {
        return false;
    }

    public function delete(User $user, AmbassadorPoint $point): bool
    {
        return false;
    }

    public function forceDelete(User $user, AmbassadorPoint $point): bool
    {
        return false;
    }
}
