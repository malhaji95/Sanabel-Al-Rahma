<?php

namespace App\Policies;

use App\Models\Media;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;
use App\Services\AnonymiseService;

class MediaPolicy
{
    use DeniesReadOnlyRoles;

    public function viewAny(User $user): bool
    {
        return $this->opensScreen($user, 'upload_media', 'view_full_case');
    }

    public function view(User $user, Media $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canWrite($user, 'upload_media');
    }

    public function update(User $user, Media $model): bool
    {
        return $this->canWrite($user, 'upload_media');
    }

    /** Nothing is hard-deleted (rule 3). */
    public function delete(User $user, Media $model): bool
    {
        return $this->canWrite($user, 'upload_media');
    }

    public function forceDelete(User $user, Media $model): bool
    {
        return false;
    }

    /**
     * T-357 — ت-٣: placing or releasing a legal hold.
     *
     * The offices that carry out an erasure are the ones that decide what
     * the law keeps from it. A hold blocks a family's own request to be
     * erased, so it is not an ordinary act on a document and does not follow
     * `upload_media`: a researcher who can attach a paper must not be able to
     * make it undeletable.
     *
     * T-473 — the chairman's deputy places or releases one only while he
     * acts as the chairman, under a delegation of every key.
     */
    public function legalHold(User $user, Media $model): bool
    {
        return ! $user->isReadOnly()
            && AnonymiseService::holdsAnAuthorisedOffice($user);
    }
}
