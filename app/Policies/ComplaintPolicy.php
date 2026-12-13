<?php

namespace App\Policies;

use App\Models\Complaint;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

class ComplaintPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'handle_complaint', 'file_complaint');
    }

    /*
     | T-416 — «لا يحقق الشخص في شكوى عليه». The person a ticket is about
     | neither reads it nor acts on it, whatever else they hold. The list hides
     | it too (ComplaintResource), and this is the same wall for any path that
     | reaches a ticket without the list.
     */
    public function view(User $user, Complaint $model): bool
    {
        return ! $model->isAbout($user)
            && $this->viewAny($user)
            && (! $model->is_confidential || $user->can_('read_confidential_complaint'));
    }

    /*
     | T-417 — reading a confidential report and acting on one are two keys
     | (T-257), and the second was checked nowhere: it sat in the matrix and in
     | WRITE_PERMISSIONS and no policy asked for it. Anybody who could read a
     | confidential ticket and handle ordinary ones could therefore change a
     | confidential one. Latent while only the two directors hold all three;
     | a wall that depends on who happens to be seated is not one.
     */
    private function mayActOn(User $user, Complaint $model): bool
    {
        return ! $model->isAbout($user)
            && $this->canWrite($user, 'handle_complaint')
            && (! $model->is_confidential || $this->canWrite($user, 'handle_confidential_complaint'));
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'handle_complaint');
    }

    public function update(User $user, Complaint $model): bool
    {
        return $this->mayActOn($user, $model);
    }

    /** Nothing is hard-deleted (rule 3). */
    public function delete(User $user, Complaint $model): bool
    {
        return $this->mayActOn($user, $model);
    }

    public function forceDelete(User $user, Complaint $model): bool
    {
        return false;
    }
}
