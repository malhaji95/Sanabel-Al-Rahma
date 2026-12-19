<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\CaseReopenRequest;
use App\Models\ChangeRequest;
use App\Models\Delivery;
use App\Models\HouseholdMember;
use App\Models\Scopes\RegionScope;
use App\Models\Setting;
use App\Models\User;
use App\Policies\BeneficiaryPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * docs/03-rules.md §9, §10, §11 and the status flow in T-11.
 * A `status` column is the whole state machine — no package, no abstraction.
 */
class CaseService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly AssessmentService $assessments,
    ) {}

    /**
     * Verification passes through the delegate and then the area supervisor
     * before it reaches the admin, as the master phases document requires.
     * A file may be submitted from a draft or after a reassessment was asked for.
     */
    /*
     | T-206 — «returned» belongs in the delegate's queue exactly as
     | «pending_visit» does: the file is theirs to correct and hand back up.
     | What changed is that it is no longer *called* «بانتظار الزيارة».
     */
    public const AWAITING_FIELD = ['draft', 'pending_visit', 'returned', 'needs_reassessment'];

    /** The delegate's sign-off: the family was visited and the file matches. */
    /**
     * T-144 — «الجمعية لازم دورها من التسجيل كفقير وبعدها يذهب الى المندوب
     * الميداني», 28 October.
     *
     * A draft is «I am still typing this». A file waiting on a visit is «I
     * have finished, it is yours now». Both statuses already sat in the
     * delegate's queue, so the two sentences were one row apart and nobody
     * could tell them apart — which is exactly what the association is
     * describing: their part ends at registration, and the hand-over should
     * be something they do rather than something the queue infers.
     *
     * The consents are the model's own gate (T-74): a file does not leave
     * draft without both, and that refusal stands here untouched.
     */
    public function sendToField(Beneficiary $case, User $sender): Beneficiary
    {
        if ($case->status !== 'draft') {
            throw new \RuntimeException(__('sanabel.cases.only_a_draft_is_sent'));
        }

        $case->forceFill(['status' => 'pending_visit'])->save();

        /*
         | The delegates whose own region covers the file. Not every delegate
         | in the governorate: a file in one village is not work for the
         | delegate of another, and a notification nobody can act on teaches
         | people to stop reading notifications.
         */
        foreach ($this->fieldAccountsFor($case) as $userId) {
            $this->notifications->send($userId, 'case_awaiting_visit', [
                'file_number' => $case->file_number,
            ]);
        }

        return $case->refresh();
    }

    /**
     * The accounts that do the visiting where this file is.
     *
     * @return array<int,int>
     */
    private function fieldAccountsFor(Beneficiary $case): array
    {
        $lineage = [];
        $region = $case->region;

        while ($region) {
            $lineage[] = $region->id;
            $region = $region->parent;
        }

        return User::query()
            ->where('is_active', true)
            ->whereIn('region_id', $lineage)
            ->whereHas('role', fn ($q) => $q->whereIn('key', BeneficiaryPolicy::FIELD_VERIFIERS))
            ->pluck('id')
            ->all();
    }

    public function verifyInField(Beneficiary $case, User $delegate): Beneficiary
    {
        if (! in_array($case->status, self::AWAITING_FIELD, true)) {
            throw new \RuntimeException(__('sanabel.cases.not_awaiting_field'));
        }

        /*
         | 16 Oct 2026 — a partner association enters the file and signs
         | nothing on it. The step says somebody went to the house, so it
         | belongs to the people who do the visiting. Checked here as well as
         | in the policy: the screen asks the policy, and this is what answers
         | a call that did not come from the screen.
         */
        if (! in_array($delegate->role?->key, BeneficiaryPolicy::FIELD_VERIFIERS, true)) {
            throw new \RuntimeException(__('sanabel.cases.field_verifier_only'));
        }

        // T-305 — nobody moves a file they have not answered for, and a
        // stated tie takes them off the deciding of it.
        app(ConflictOfInterest::class)->guard($case, $delegate, 'verify');

        $case->forceFill([
            'status' => 'verified',
            'field_verified_by' => $delegate->getKey(),
            'field_verified_at' => now(),
        ])->save();

        return $case->refresh();
    }

    /**
     * The area supervisor's sign-off, which puts the file in front of the
     * admin. Whoever verified it in the field cannot also endorse it: two
     * sign-offs by one person are one sign-off.
     */
    public function endorse(Beneficiary $case, User $supervisor): Beneficiary
    {
        if ($case->status !== 'verified') {
            throw new \RuntimeException(__('sanabel.cases.not_awaiting_endorsement'));
        }

        if ($case->field_verified_by !== null && $case->field_verified_by === $supervisor->getKey()) {
            throw new \RuntimeException(__('sanabel.cases.self_endorsement_blocked'));
        }

        // T-305 — that guards a person against their own hand; this guards
        // the file against the hand of a cousin.
        app(ConflictOfInterest::class)->guard($case, $supervisor, 'endorse');

        $case->forceFill([
            'status' => 'pending_approval',
            'endorsed_by' => $supervisor->getKey(),
            'endorsed_at' => now(),
        ])->save();

        return $case->refresh();
    }

    /**
     * Separation of duties — the creator can never be the final approver, and
     * the admin only sees a file the two field steps have already passed.
     */
    public function approve(Beneficiary $case, User $approver): Beneficiary
    {
        if ($case->status !== 'pending_approval') {
            throw new \RuntimeException(__('sanabel.cases.not_awaiting_approval'));
        }

        if ($case->created_by !== null && $case->created_by === $approver->getKey()) {
            throw new \RuntimeException(__('sanabel.cases.self_approval_blocked'));
        }

        // T-305 — approving and refusing are both deciding, and a tie bars
        // a person from either: saying «no» to a stranger's file on behalf
        // of a cousin's is the same conflict read the other way round.
        app(ConflictOfInterest::class)->guard($case, $approver, 'approve');

        /*
         | T-484 — «المخوّل باستلام الدعم نيابة عنهم بعد التحقق والاعتماد».
         | A caretaker receives other people's money, so the paper that says
         | they care for these minors is on the file before it is approved;
         | approving it is the verification.
         */
        if ($case->receivesForMinors() && ! $case->hasGuardianshipProof()) {
            throw new \RuntimeException(__('sanabel.cases.caretaker_proof_missing'));
        }

        // T-484 — one person, one live file, read again at the decision.
        $this->refuseIfPeopleHeldElsewhere($case, $approver);

        return DB::transaction(function () use ($case, $approver) {
            $case->forceFill([
                'status' => 'approved',
                'approved_by' => $approver->getKey(),
                'approved_at' => now(),
                'reject_reason_ar' => null,
            ])->save();

            $this->notifications->send($case->created_by, 'case_approved', [
                'file_number' => $case->file_number,
            ]);

            return $case->refresh();
        });
    }

    public function reject(Beneficiary $case, User $approver, string $reasonAr): Beneficiary
    {
        if (blank($reasonAr)) {
            throw new \RuntimeException(__('sanabel.cases.reject_reason_required'));
        }

        if ($case->created_by !== null && $case->created_by === $approver->getKey()) {
            throw new \RuntimeException(__('sanabel.cases.self_approval_blocked'));
        }

        // T-305 — approving and refusing are both deciding, and a tie bars
        // a person from either: saying «no» to a stranger's file on behalf
        // of a cousin's is the same conflict read the other way round.
        app(ConflictOfInterest::class)->guard($case, $approver, 'approve');

        $case->forceFill([
            'status' => 'rejected',
            'approved_by' => $approver->getKey(),
            'approved_at' => now(),
            'reject_reason_ar' => $reasonAr,
        ])->save();

        $this->notifications->send($case->created_by, 'case_rejected', [
            'file_number' => $case->file_number,
        ]);

        // A revoked approval hides the job profile with it.
        $case->jobProfile?->update(['status' => 'hidden']);

        return $case->refresh();
    }

    /**
     * T-125 — the file goes back to the field, with the note that sent it.
     *
     * «المشرف دخل وعطاه ملاحظات بعد المندوب, كيف بترجع الحالة للمندوب؟»,
     * 26 October. There was no answer: a supervisor could endorse a file or
     * leave it sitting, and rejection is the director's word and means the
     * family was refused — not that a page of the form is missing.
     *
     * So this is the third thing that can happen to a file in review. It
     * goes back to «بانتظار الزيارة», which is where the delegate's own
     * queue reads from, and the note is written where the next person to
     * open the file will read it. Nothing about the family is decided by it.
     */
    public function returnToField(Beneficiary $case, User $reviewer, string $noteAr): Beneficiary
    {
        if (blank($noteAr)) {
            throw new \RuntimeException(__('sanabel.cases.return_note_required'));
        }

        if (! in_array($case->status, ['verified', 'pending_approval'], true)) {
            throw new \RuntimeException(__('sanabel.cases.not_returnable'));
        }

        return DB::transaction(function () use ($case, $noteAr) {
            $case->forceFill([
                // T-206 — its own name, so the delegate reads «أُعيد للتعديل»
                // and goes looking for the note instead of «بانتظار الزيارة»
                // and wondering why a file they already finished came back.
                'status' => 'returned',
                'reject_reason_ar' => $noteAr,
                // The sign-offs below this step are given back: whoever
                // picks the file up next signs it themselves.
                'field_verified_by' => null,
                'field_verified_at' => null,
                'endorsed_by' => null,
                'endorsed_at' => null,
            ])->save();

            $this->notifications->send($case->created_by, 'case_returned', [
                'file_number' => $case->file_number,
            ]);

            return $case->refresh();
        });
    }

    public function publish(Beneficiary $case): Beneficiary
    {
        if ($case->status !== 'approved') {
            throw new \RuntimeException('Only an approved case can be published.');
        }

        $case->forceFill(['status' => 'published', 'published_at' => now()])->save();

        return $case->refresh();
    }

    /*
     | T-267 — nothing called this until now: the status existed, the policy
     | existed, and there was no button. A file could be rejected, closed or
     | graduated, and never paused.
     |
     | The reason is required for the same cause graduation's is: a family
     | whose help stopped is owed a written why, and whoever reopens the
     | file months later has nothing else to read.
     */
    public function suspend(Beneficiary $case, string $reasonAr): Beneficiary
    {
        if (blank(trim($reasonAr))) {
            throw new \RuntimeException(__('sanabel.cases.suspension_reason_required'));
        }

        $case->forceFill(['status' => 'suspended', 'reject_reason_ar' => trim($reasonAr)])->save();
        $case->jobProfile?->update(['status' => 'hidden']);

        return $case->refresh();
    }

    /**
     * The other ending: a family that no longer needs help.
     *
     * T-243 — «ما بدنا تظهر بتقاريرنا أسر متخرجة من الفقر وهي فعليًا مجرد
     * ملفات انتهت إجراءاتها», 4 November. So graduation is not something a
     * file drifts into: it says why, in writing, the way a suspension does.
     * Nothing calls this yet — there is no button for it, because the
     * association has not said who decides that a family has grown out of
     * needing help, or on what evidence. The reason is here so that
     * whenever that button is drawn it cannot be drawn without one.
     */
    public function graduate(Beneficiary $case, string $reasonAr): Beneficiary
    {
        if (blank(trim($reasonAr))) {
            throw new \RuntimeException(__('sanabel.cases.graduation_reason_required'));
        }

        $case->forceFill([
            'status' => 'graduated',
            'reject_reason_ar' => trim($reasonAr),
        ])->save();

        return $case->refresh();
    }

    /**
     * Rule 9 — funding is not completion. A case closes only when a delivery
     * row exists with proof.
     */
    public function close(Beneficiary $case): Beneficiary
    {
        $hasProof = $case->deliveries()
            ->whereNotNull('proof_media_id')
            ->whereNotNull('confirmed_at')
            ->exists();

        if (! $hasProof) {
            throw new \RuntimeException(__('sanabel.cases.close_requires_proof'));
        }

        /*
         | T-239 — `closed`, not `graduated`. The button says «إغلاق الملف»
         | and now so does the file. Graduation is the other ending, and
         | `graduate()` above still writes it.
         */
        $case->forceFill(['status' => 'closed'])->save();

        return $case->refresh();
    }

    /*
     |---------------------------------------------------------------------
     | T-239 — reopening a file that had ended.
     |---------------------------------------------------------------------
     |
     | «نحتاج قائمة أسباب منظمة، وسجلًا يوضح من طلب إعادة الفتح ومن وافق
     | عليه. ويعود الملف لمرحلة الدراسة أو التحقق المناسبة، وتُراجع أولويته
     | حسب بياناتها الحالية», 3 November.
     |
     | Four decisions, and only the first is ours:
     |
     |   · the reasons are the association's own words, held as a setting
     |     they edit on the settings screen. A reason not on their list is
     |     refused, so the record stays countable.
     |   · two hands, as everywhere else on a file: one account asks and
     |     another decides, and not the same person twice.
     |   · where the file goes back to is read off the file itself. An
     |     assessment still inside its validity window is a study the
     |     association has already done, so the file returns to the
     |     approval desk; an expired one is no study at all, so the file
     |     returns to a draft and walks the field path again. That is
     |     «مرحلة الدراسة أو التحقق المناسبة» answered from the data
     |     rather than from a table of guesses per ending.
     |   · the priority is not set here at all. It is recomputed from the
     |     household's current figures the moment the file is assessed
     |     again, which is what the path above makes it do.
     */

    /** The association's own reasons for reopening a file. Data, not code. */
    public static function reopenReasons(): array
    {
        return array_values(array_filter(array_map(
            fn ($reason) => trim((string) $reason),
            (array) Setting::value(
                'reopen_reasons',
                config('sanabel.setting_defaults.reopen_reasons')
            ),
        )));
    }

    public function requestReopen(
        Beneficiary $case,
        User $requester,
        string $reasonAr,
        ?string $noteAr = null,
    ): CaseReopenRequest {
        if (! in_array($case->status, Beneficiary::REOPENABLE_STATUSES, true)) {
            throw new \RuntimeException($case->status === 'merged'
                ? __('sanabel.reopen.merged_not_reopenable')
                : __('sanabel.reopen.not_ended'));
        }

        $reasonAr = trim($reasonAr);

        if (! in_array($reasonAr, static::reopenReasons(), true)) {
            throw new \RuntimeException(__('sanabel.reopen.reason_not_on_list'));
        }

        // One open request at a time. Two would race each other to put the
        // same file back, and the second would read as a decision nobody took.
        if ($case->reopenRequests()->where('status', 'pending')->exists()) {
            throw new \RuntimeException(__('sanabel.reopen.already_pending'));
        }

        return CaseReopenRequest::create([
            'beneficiary_id' => $case->getKey(),
            'from_status' => $case->status,
            'reason_ar' => $reasonAr,
            'note_ar' => filled($noteAr) ? trim($noteAr) : null,
            'status' => 'pending',
            'requested_by' => $requester->getKey(),
        ]);
    }

    /**
     * Where a reopened file goes back to: the approval desk if its last
     * assessment is still valid, a fresh draft if it is not.
     */
    public function reopenTarget(Beneficiary $case): string
    {
        $validDays = (int) Setting::value(
            'assessment_valid_days',
            config('sanabel.setting_defaults.assessment_valid_days')
        );

        $assessedAt = $case->last_assessment_at;

        return $assessedAt && $assessedAt->copy()->addDays($validDays)->isFuture()
            ? 'pending_approval'
            : 'draft';
    }

    public function approveReopen(
        CaseReopenRequest $request,
        User $decider,
    ): CaseReopenRequest {
        $this->guardReopenDecision($request, $decider);

        /*
         | T-484 — a closed file freed its people, and one of them may have
         | been filed elsewhere since: a grandson moved to his uncle's file.
         | Reopening this one would put him on two live files again.
         */
        $this->refuseIfPeopleHeldElsewhere($request->beneficiary, $decider);

        return DB::transaction(function () use ($request, $decider) {
            $case = $request->beneficiary;
            $target = $this->reopenTarget($case);

            $case->forceFill(['status' => $target])->save();

            $request->forceFill([
                'status' => 'approved',
                'decided_by' => $decider->getKey(),
                'decided_at' => now(),
                'to_status' => $target,
            ])->save();

            $this->notifications->send(
                $request->requested_by,
                'case_reopen_approved',
                ['file_number' => $case->file_number],
            );

            return $request->refresh();
        });
    }

    public function refuseReopen(
        CaseReopenRequest $request,
        User $decider,
        string $noteAr,
    ): CaseReopenRequest {
        $this->guardReopenDecision($request, $decider);

        if (blank(trim($noteAr))) {
            throw new \RuntimeException(__('sanabel.reopen.refusal_note_required'));
        }

        $request->forceFill([
            'status' => 'refused',
            'decided_by' => $decider->getKey(),
            'decided_at' => now(),
            'decision_note_ar' => trim($noteAr),
        ])->save();

        $this->notifications->send(
            $request->requested_by,
            'case_reopen_refused',
            ['file_number' => $request->beneficiary?->file_number],
        );

        return $request->refresh();
    }

    /**
     * T-484 — the applicant's number and every member's, as the file holds
     * them now, against every other live file. The forms ask the same of a
     * number as it is typed; this is asked where a file becomes live again
     * or for the first time, so two files that came to share a person
     * (before the check existed, or through a reopening) do not both pay.
     */
    private function refuseIfPeopleHeldElsewhere(Beneficiary $case, User $reader): void
    {
        $hashes = [
            $case->national_id_hash,
            ...$case->members()->whereNotNull('national_id_hash')->pluck('national_id_hash')->all(),
        ];

        foreach ($hashes as $hash) {
            if ($why = app(DuplicateService::class)->hashHeldByAnotherFile($hash, $case, $reader)) {
                throw new \RuntimeException($why);
            }
        }
    }

    private function guardReopenDecision(CaseReopenRequest $request, User $decider): void
    {
        if ($request->status !== 'pending') {
            throw new \RuntimeException(__('sanabel.reopen.already_decided'));
        }

        // The hand that asks is not the hand that agrees, as on the file
        // itself (`self_approval_blocked`).
        if ($request->requested_by && (int) $request->requested_by === (int) $decider->getKey()) {
            throw new \RuntimeException(__('sanabel.reopen.self_decision_blocked'));
        }
    }

    public function confirmDelivery(Beneficiary $case, User $confirmer, string $type, int $proofMediaId, ?int $donationId = null): Delivery
    {
        return Delivery::create([
            'beneficiary_id' => $case->getKey(),
            'donation_id' => $donationId,
            'type' => $type,
            'proof_media_id' => $proofMediaId,
            'confirmed_by' => $confirmer->getKey(),
            'confirmed_at' => now(),
        ]);
    }

    /**
     * Rule 7 (backlog T-13) — after approval, edits go through review.
     * A material field triggers a recompute when the change is applied.
     *
     * The request targets the record that actually holds the field. Fifteen of
     * the seventeen material fields live on the housing row, an income, a
     * member or a health record rather than on the case itself; pointing every
     * request at the beneficiary meant the before/after was empty and the
     * approved change was filled into a model that does not have the column,
     * so it was silently never applied.
     */
    public function requestChange(
        Beneficiary $case,
        User $requester,
        array $payload,
        string $reasonAr,
        ?Model $target = null,
    ): ChangeRequest {
        /*
         | T-61 (AUTH-03) — refused here, where the request is raised, rather
         | than at approval. The payload was any array at all and an approved
         | one is filled straight into the model, so a request whose stated
         | reason was "a phone number" could carry status and published_at and
         | take a draft file past every step of the approval chain.
         */
        $forbidden = ChangeRequest::fieldsNotChangeable($payload);

        if ($forbidden !== []) {
            throw new \RuntimeException(__('sanabel.cases.field_not_changeable', [
                'fields' => implode('، ', $forbidden),
            ]));
        }

        if ($payload === []) {
            throw new \RuntimeException(__('sanabel.cases.change_needs_a_field'));
        }

        $target ??= $this->resolveChangeTarget($case, $payload);

        $old = collect($payload)
            ->keys()
            ->filter(fn (string $field) => array_key_exists($field, $target->getAttributes()))
            ->mapWithKeys(fn (string $field) => [$field => $target->{$field}])
            ->all();

        return ChangeRequest::create([
            'entity_type' => $target::class,
            'entity_id' => $target->getKey(),
            'beneficiary_id' => $case->getKey(),
            'payload_json' => $payload,
            /*
             | T-230 — the previous value as the model reads it, not as the
             | table holds it.
             |
             | `getAttributes()` is the raw row, so for an encrypted column
             | it handed over the ciphertext: the approver comparing «before»
             | against «after» was shown a base64 block on one side and a
             | telephone number on the other. Read through the casts both
             | sides are the same kind of thing, and the column they are
             | stored in is encrypted either way.
             */
            'old_json' => $old,
            'reason_ar' => $reasonAr,
            // T-496 — the old kinship too: a row leaving «زوجة» moves the need.
            'is_material' => ChangeRequest::isMaterial($payload, $old),
            'requested_by' => $requester->getKey(),
            'status' => 'pending',
        ]);
    }

    /**
     * Which record a payload belongs to. The case and its housing row are the
     * two a payload can name on its own; a family may have several incomes,
     * members or health records, so one of those has to be passed explicitly
     * rather than guessed at.
     */
    private function resolveChangeTarget(Beneficiary $case, array $payload): Model
    {
        $fields = array_keys($payload);

        if ($fields === array_values(array_intersect($fields, array_keys($case->getAttributes())))) {
            return $case;
        }

        $housing = $case->housing()->first();

        if ($housing && $fields === array_values(array_intersect($fields, array_keys($housing->getAttributes())))) {
            return $housing;
        }

        throw new \InvalidArgumentException(
            'A change to '.implode(', ', $fields).' must name the record it belongs to.'
        );
    }

    /**
     * T-59 (PAY-05) — two people, never one.
     *
     * Nobody approves their own request. It mattered least on a band and most
     * on the wallet: one account could otherwise raise a change to where a
     * family's money is sent and wave it through itself.
     */
    public function approveChange(ChangeRequest $request, User $reviewer): ChangeRequest
    {
        if ($request->requested_by && (int) $request->requested_by === (int) $reviewer->getKey()) {
            throw new \RuntimeException(__('sanabel.cases.change_needs_another_person'));
        }

        return DB::transaction(function () use ($request, $reviewer) {
            $model = $request->entity_type::findOrFail($request->entity_id);

            $payload = $request->payload_json;

            /*
             | The hash is what rule 11 matches a duplicate on, and it is not a
             | field a request may name. Changing the number without it left
             | duplicate detection silently pointing at the old one.
             */
            if ($model instanceof Beneficiary && array_key_exists('national_id_encrypted', $payload)) {
                $payload['national_id_hash'] = Beneficiary::hashNationalId(
                    (string) $payload['national_id_encrypted']
                );
            }

            /*
             | T-484 — a corrected number is checked as a typed one is: a
             | person already on another live file is not written onto this.
             */
            if (array_key_exists('national_id_encrypted', $payload)
                && ($model instanceof Beneficiary || $model instanceof HouseholdMember)) {
                $file = $model instanceof Beneficiary
                    ? $model
                    : $model->beneficiary()->withoutGlobalScope(RegionScope::class)->first();

                if ($why = app(DuplicateService::class)->heldByAnotherFile((string) $payload['national_id_encrypted'], $file, $reviewer)) {
                    throw new \RuntimeException($why);
                }
            }

            /*
             | T-484 — «صفة صاحب الطلب» changed by a request: the approval
             | of the request is the verification, so the proof of care is
             | on the file before it is given (the model's guard stands
             | aside while an approved change is applied).
             */
            if ($model instanceof Beneficiary
                && ($payload['applicant_capacity'] ?? null) === Beneficiary::CARETAKER
                && ! $model->hasGuardianshipProof()) {
                throw new \RuntimeException(__('sanabel.cases.caretaker_proof_before_change'));
            }

            // The one path allowed to write a live file's payment details.
            // fill(), not forceFill(): the allowlist above is the gate, and
            // each model's fillable list stays as the second one.
            // T-482 — `dependent` is the rules' answer and no request names
            // it, so it follows the age, the study and the income it is read
            // from, as it does on the screen and from the field.
            Beneficiary::applyingApprovedChange(
                fn () => $this->rederiveDependency($model->fill($payload), $payload)->save()
            );

            // T-482 — a file always has somebody the support is for. Thrown
            // inside the transaction, so the change is not kept. T-496 — the
            // spouse of a married applicant is one of them, and a member
            // row made «زوج/ة» takes the spouse on file's place.
            if (array_intersect_key($payload, array_flip(['counted_in_need', 'spouse_counted_in_need', 'marital_status', 'relation'])) !== []) {
                $file = $model instanceof Beneficiary
                    ? $model->fresh()
                    : $model->beneficiary()->withoutGlobalScope(RegionScope::class)->first();

                if ($file->householdSize() === 0) {
                    throw new \RuntimeException(__('sanabel.beneficiary.nobody_in_need'));
                }
            }

            $request->forceFill([
                'status' => 'approved',
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
            ])->save();

            // T-482 — a birth year that makes a son an adult moves the score
            // through `dependent`, which the request itself did not name.
            if ($request->is_material || $model->wasChanged('dependent')) {
                $case = $model instanceof Beneficiary ? $model : $model->beneficiary;
                $this->assessments->create($case, status: 'approved');
            }

            return $request->refresh();
        });
    }

    /**
     * T-482 — the rules' answer about dependency, written again when a field
     * it is read from is in the payload: the applicant's date of birth and
     * work income, a member's year of birth and study.
     */
    private function rederiveDependency(Model $model, array $payload): Model
    {
        $fields = array_keys($payload);

        if ($model instanceof Beneficiary
            && array_intersect($fields, ['birth_date', 'work_income']) !== []
            && $model->birth_date !== null) {
            $model->dependent = DependencyRules::isDependent(
                (int) $model->birth_date->diffInYears(now()),
                isStudent: false,
                hasOwnIncome: (int) $model->work_income > 0,
            );
        }

        if ($model instanceof HouseholdMember
            && array_intersect($fields, ['birth_year', 'occupation', 'is_student']) !== []
            && $model->birth_year !== null) {
            $model->dependent = DependencyRules::isDependent(
                (int) date('Y') - (int) $model->birth_year,
                $model->occupation === 'student' || (bool) $model->is_student,
                false,
            );
        }

        return $model;
    }

    public function rejectChange(ChangeRequest $request, User $reviewer, string $noteAr): ChangeRequest
    {
        $request->forceFill([
            'status' => 'rejected',
            'reviewed_by' => $reviewer->getKey(),
            'reviewed_at' => now(),
            'review_note_ar' => $noteAr,
        ])->save();

        return $request->refresh();
    }

    /**
     * Rule 10 — past due becomes a flag and a demotion in ranking.
     * Existing support is never stopped.
     */
    public function flagOverdueReassessments(): int
    {
        $due = Beneficiary::query()
            ->whereIn('status', ['published', 'approved'])
            ->whereNotNull('next_assessment_due_at')
            ->where('next_assessment_due_at', '<=', now())
            ->get();

        foreach ($due as $case) {
            $case->forceFill(['status' => 'needs_reassessment'])->save();

            $this->notifications->send($case->created_by, 'reassessment_due', [
                'file_number' => $case->file_number,
            ]);
        }

        return $due->count();
    }
}
