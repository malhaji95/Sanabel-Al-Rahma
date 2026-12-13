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
        return ! $model->isAbout($user) && $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'handle_complaint');
    }

    public function update(User $user, Complaint $model): bool
    {
        return ! $model->isAbout($user) && $this->canWrite($user, 'handle_complaint');
    }

    /** Nothing is hard-deleted (rule 3). */
    public function delete(User $user, Complaint $model): bool
    {
        return ! $model->isAbout($user) && $this->canWrite($user, 'handle_complaint');
    }

    public function forceDelete(User $user, Complaint $model): bool
    {
        return false;
    }
}
