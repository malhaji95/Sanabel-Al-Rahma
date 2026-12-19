<?php

namespace App\Policies;

use App\Models\Complaint;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;

class ComplaintPolicy
{
    use DeniesReadOnlyRoles;

    /*
     | T-499 — and the oversight committee, which handles the reports that
     | reach nobody but it and the chairman, and holds neither complaint key
     | of the general desk.
     */
    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'handle_complaint', 'file_complaint', 'read_confidential_complaint');
    }

    /*
     | T-416 — «لا يحقق الشخص في شكوى عليه». The person a ticket is about
     | neither reads it nor acts on it, whatever else they hold. The list hides
     | it too (ComplaintResource), and this is the same wall for any path that
     | reaches a ticket without the list.
     */
    public function view(User $user, Complaint $model): bool
    {
        if ($model->isAbout($user) || ! $this->viewAny($user)) {
            return false;
        }

        if ($model->is_confidential) {
            /*
             | T-499 — a confidential report, an oversight note, or a
             | complaint against the executive director or his deputy is read
             | by the holders of the reading key — the oversight committee and
             | the chairman (PermissionService::ONLY_HELD_BY) — and by nobody
             | else, whatever else they hold.
             */
            return $user->can_('read_confidential_complaint');
        }

        /*
         | T-422 — the same answer the list gives. Somebody who may file a
         | complaint but not handle one reads only the tickets they filed; the
         | list said so and this did not, so any future screen that asked the
         | policy instead of the list would have shown a delegate every
         | family's complaint.
         */
        $readsAll = $user->can_('handle_complaint')
            || $user->isAdmin()
            || $user->hasRole('council', 'board_director', 'deputy_board_director');

        return $readsAll || in_array((int) $user->getKey(), [(int) $model->created_by, (int) $model->submitted_by], true);
    }

    /*
     | T-417 — reading a confidential report and acting on one are two keys
     | (T-257), and the second was checked nowhere: it sat in the matrix and in
     | WRITE_PERMISSIONS and no policy asked for it. Anybody who could read a
     | confidential ticket and handle ordinary ones could therefore change a
     | confidential one. Latent while only the two directors hold all three;
     | a wall that depends on who happens to be seated is not one.
     */
    /*
     | T-499 — a ticket that goes to oversight asks the confidential keys and
     | not the general desk's: the oversight committee handles it, read-only
     | everywhere else (PermissionService::READ_ONLY_MAY_HOLD), and holds no
     | `handle_complaint`. has() applies hard rule 1 with its one exception.
     */
    private function mayActOn(User $user, Complaint $model): bool
    {
        if ($model->isAbout($user)) {
            return false;
        }

        if ($model->is_confidential) {
            return $this->permissions()->has($user, 'handle_confidential_complaint')
                && $this->permissions()->has($user, 'read_confidential_complaint');
        }

        return $this->canWrite($user, 'handle_complaint');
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
