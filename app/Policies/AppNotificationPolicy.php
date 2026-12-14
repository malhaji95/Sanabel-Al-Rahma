<?php

namespace App\Policies;

use App\Models\AppNotification;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

/**
 * T-425 — the sends that did not arrive. A system screen, read by whoever
 * keeps the settings (the retry policy is one of them) and by the overseers;
 * a retry is a write, so it needs the key itself and never a read-only role.
 *
 * Rows are written by the service alone: nobody creates, edits or deletes one
 * from a panel.
 */
class AppNotificationPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'edit_config');
    }

    public function view(User $user, AppNotification $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AppNotification $model): bool
    {
        return false;
    }

    public function delete(User $user, AppNotification $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, AppNotification $model): bool
    {
        return false;
    }

    /** Only a send that did not arrive is sent again. */
    public function retry(User $user, AppNotification $model): bool
    {
        return $this->canWrite($user, 'edit_config')
            && in_array($model->status, ['retrying', 'failed'], true);
    }

    /**
     * T-446 — a notice in the inbox is opened by the account it was written
     * to, and by nobody else: not an overseer, not the holder of every key.
     */
    public function open(User $user, AppNotification $model): bool
    {
        return $model->channel === 'in_app'
            && (int) $model->recipient_id === (int) $user->getKey();
    }
}
