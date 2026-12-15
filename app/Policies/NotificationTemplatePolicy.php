<?php

namespace App\Policies;

use App\Models\NotificationTemplate;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-480 — the same door as the settings screen: `edit_config`. A template
 * is never created nor deleted by hand; there is one row per template the
 * system sends.
 */
class NotificationTemplatePolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'edit_config');
    }

    public function view(User $user, NotificationTemplate $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, NotificationTemplate $model): bool
    {
        return $this->canWrite($user, 'edit_config');
    }

    public function delete(User $user, NotificationTemplate $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, NotificationTemplate $model): bool
    {
        return false;
    }
}
