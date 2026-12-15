<?php

namespace App\Policies;

use App\Models\Beneficiary;
use App\Models\User;
use App\Policies\Concerns\DeniesReadOnlyRoles;
use App\Services\CaseService;

class BeneficiaryPolicy
{
    use DeniesReadOnlyRoles;

    /** Hard rule 2 — a donor never receives a full case, only MaskedCaseResource. */
    public function viewAny(User $user): bool
    {
        return $this->canRead($user, 'view_full_case');
    }

    public function view(User $user, Beneficiary $case): bool
    {
        if (! $this->canRead($user, 'view_full_case')) {
            return false;
        }

        return $this->inScope($user, $case);
    }

    /**
     * A file is opened down the approved chain only — the delegate, the
     * association, the case officer. The system administrator holds every
     * permission because the role is technical, and that is exactly why it does
     * not open a family file: the chain would start at the end that can also
     * approve it.
     */
    public const CANNOT_CREATE_CASE = ['admin'];

    public function create(User $user): bool
    {
        if (in_array($user->role?->key, self::CANNOT_CREATE_CASE, true)) {
            return false;
        }

        return $this->canWrite($user, 'create_case');
    }

    public function update(User $user, Beneficiary $case): bool
    {
        if (! $this->canWrite($user, 'edit_draft') || ! $this->inScope($user, $case)) {
            return false;
        }

        /*
         | After approval, edits go through change_requests, not straight
         | writes.
         |
         | T-105 — the exception here used to be the system administrator,
         | which made the one account that decides nothing the only account
         | that could rewrite an approved file without asking anybody. It is
         | now whoever may approve a change to such a file: the same person
         | the change request would have gone to, so the exception no longer
         | routes around the rule, it names its destination.
         |
         | The screen itself has to stay open to somebody, because the
         | anonymisation and the closing of a file both live on it, and both
         | are only ever done to a file that has already been approved.
         */
        if (in_array($case->status, ['approved', 'published'], true)
            && ! $this->canWrite($user, 'approve_change')) {
            return false;
        }

        if ($this->permissions()->scopeFor($user, 'edit_draft') === 'own') {
            return $case->created_by === $user->getKey();
        }

        return true;
    }

    /** Separation of duties — the creator can never be the final approver. */
    public function approve(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'approve_case')
            && $case->created_by !== $user->getKey();
    }

    public function reject(User $user, Beneficiary $case): bool
    {
        return $this->approve($user, $case);
    }

    public function publish(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'approve_case') && $case->status === 'approved';
    }

    public function suspend(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'suspend_graduate');
    }

    public function merge(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'merge_duplicates');
    }

    /**
     * T-424 — closing a risk flag after review. The people who already decide
     * whether two files are one family, inside their own scope.
     */
    public function reviewRiskFlag(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'merge_duplicates') && $this->inScope($user, $case);
    }

    public function recordVisit(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'record_visit') && $this->inScope($user, $case);
    }

    /**
     * The delegate's field sign-off, inside their own region and nowhere else.
     *
     * 16 Oct 2026 — «الجمعيات الخيرية بالأصل ما عندها صلاحية اعتماد بصفة محقق
     * ميداني. هي صفة شريك بتدخل البيانات، وراح تكون من مسؤولية المندوب
     * الميداني هو اللي يحقق».
     *
     * A partner association enters the file and signs nothing on it. The step
     * exists so that somebody who went to the house says the file matches
     * what they saw, and the partner that wrote the file is not that
     * somebody. Held to the roles that do the visiting rather than to
     * `recommend` alone, which a partner holds for its own files.
     */
    public const FIELD_VERIFIERS = ['delegate', 'area_supervisor', 'deputy_area_supervisor'];

    /**
     * T-448 — «مدير ومسؤولي المسار الصحي ضمن نطاق اختصاصهم». Their
     * `view_full_case` is 'all' so that they open a file at all; what they
     * open is the files on the health path, and nothing else of the families.
     */
    public const HEALTH_PATH_ROLES = ['health_path_manager', 'health_path_officer'];

    public function verifyInField(User $user, Beneficiary $case): bool
    {
        return in_array($user->role?->key, self::FIELD_VERIFIERS, true)
            && $this->canWrite($user, 'recommend')
            && $this->inScope($user, $case)
            && in_array($case->status, CaseService::AWAITING_FIELD, true);
    }

    /**
     * The area supervisor's endorsement. Held to the role rather than the
     * permission alone: `recommend` is also a delegate's, and the point of the
     * step is that a second person in a supervising role looked at the file.
     */
    public function endorse(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'recommend')
            && $this->inScope($user, $case)
            && $case->status === 'verified'
            && $case->field_verified_by !== $user->getKey()
            // T-105 — the administrator is no longer among them: an
            // endorsement is a judgement about a family.
            && $user->hasRole('area_supervisor', 'case_officer');
    }

    /**
     * T-125 — sending a file back to the field for completion.
     *
     * The people who read it before it is approved: the supervisor who would
     * endorse it, the case officer, and the accounts that approve. It is not
     * a judgement about the family — that is `reject` and it belongs to the
     * approvers alone — so it sits with whoever is holding the file up.
     */
    public function returnToField(User $user, Beneficiary $case): bool
    {
        return in_array($case->status, ['verified', 'pending_approval'], true)
            && $this->inScope($user, $case)
            && ($this->canWrite($user, 'recommend') || $this->canWrite($user, 'approve_case'));
    }

    /**
     * T-144 — handing a finished registration to the field.
     *
     * Whoever opened the file, while it is still a draft. A partner
     * association's whole part is this: it registers the household and passes
     * it on, and signs nothing after.
     */
    public function sendToField(User $user, Beneficiary $case): bool
    {
        return $case->status === 'draft'
            && $this->canWrite($user, 'edit_draft')
            && $this->inScope($user, $case)
            && ($case->created_by === $user->getKey()
                || $case->created_by === $user->association_id
                || $this->permissions()->scopeFor($user, 'edit_draft') !== 'own');
    }

    /**
     * T-442 — issuing the family's activation link: the delegate for the
     * files in their village, «مسؤول البيانات» for any. Whether this file may
     * have one at all is FamilyActivation's question, answered with a reason.
     */
    public function issueActivationLink(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'issue_family_activation') && $this->inScope($user, $case);
    }

    public function requestChange(User $user, Beneficiary $case): bool
    {
        return $this->canWrite($user, 'request_change') && $this->inScope($user, $case);
    }

    /** Nothing is ever hard-deleted (rule 3). */
    public function delete(User $user, Beneficiary $case): bool
    {
        return false;
    }

    public function forceDelete(User $user, Beneficiary $case): bool
    {
        return false;
    }

    /**
     * Hard rule 3 — an association sees its own and referred cases only.
     */
    private function inScope(User $user, Beneficiary $case): bool
    {
        if ($user->hasRole('admin', 'case_officer', 'council')) {
            return true;
        }

        /*
         | T-144 — «هذي الجمعية ليش تظهر اسماء مستفيدين وهو ماضاف شي؟»,
         | 28 October.
         |
         | Because of a branch that read the region as well as the creator,
         | added on 30 Sep so a partner could see the families of the city it
         | works in. In practice that handed a partner the full file — name,
         | members, health, debts — of every household another body had
         | registered in its city, and the association read its own screen and
         | asked why.
         |
         | docs/04-permissions.md rule 3 is the answer, and it was there all
         | along: «an association sees its own and referred cases only. Out of
         | scope lookup by national ID returns four values only». The city-wide
         | awareness that decision was after is the coordination lookup, which
         | answers «registered? assessed? supported this period? covered how
         | much» and carries no name at all.
         */
        if ($user->hasRole('association')) {
            return $case->created_by === $user->getKey()
                || ($user->association_id !== null && $case->created_by === $user->association_id);
        }

        if ($user->hasRole('beneficiary')) {
            return false;
        }

        // T-448 — the health path opens the files on the health path. T-472
        // — across the governorate, for the officer as for the manager.
        if ($user->hasRole(...self::HEALTH_PATH_ROLES) && ! $case->isOnHealthPath()) {
            return false;
        }

        return $this->permissions()->coversRegion($user, $case->region_id);
    }
}
