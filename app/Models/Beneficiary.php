<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToRegion;
use App\Models\Concerns\TracksCreator;
use App\Services\DependencyRules;
use App\Services\DuplicateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Beneficiary extends Model
{
    use Auditable, BelongsToRegion, HasFactory, SoftDeletes, TracksCreator;

    /** Rule 3 — nothing is hard-deleted. forceDelete is not used anywhere. */
    /*
     | T-206 — «المدير التنفيذي أعطى إعادة تعديل, إرجاع إلى المندوب. هو
     | المفروض ما يظهر بانتظار زيارة; لازم يظهر أنه هذا تم إرجاعه من قبل
     | المدير, مع إظهار أي شيء ملاحظة», 30 October.
     |
     | «أُعيد للتعديل» used to be written as «بانتظار الزيارة», because that
     | is the queue the delegate reads and the file does belong back in it.
     | But the two are not the same thing: one is a file that has not been
     | visited yet, the other is a file that was reviewed and sent back, and
     | the delegate who cannot tell them apart does not know a note is
     | waiting for them.
     */
    public const STATUSES = [
        'draft', 'pending_visit', 'returned', 'verified', 'pending_approval', 'approved', 'published',
        'needs_reassessment', 'suspended', 'graduated', 'closed', 'rejected', 'merged',
    ];

    /*
     | T-239 — «الملف المغلق / هناك التباس فيه اتوقع», 3 November.
     |
     | `closed` is new and `graduated` is not what it was. The button on the
     | screen said «إغلاق الملف» and the service wrote `graduated`, so the two
     | endings the association keeps apart in their own speech — a file closed
     | because its aid was delivered and proved, and a family that no longer
     | needs help — were one value in the database.
     |
     | The five endings, and which of them a file may come back from. A merged
     | file may not: it is a duplicate folded into another file, and reopening
     | it would pay one household twice. The master file is the one to reopen.
     */
    public const ENDED_STATUSES = ['rejected', 'suspended', 'graduated', 'closed', 'merged'];

    public const REOPENABLE_STATUSES = ['rejected', 'suspended', 'graduated', 'closed'];

    public function hasEnded(): bool
    {
        return in_array($this->status, self::ENDED_STATUSES, true);
    }

    /*
     | T-229 — the statuses on which the association's money may be
     | committed. Found while reading the demonstration, not reported: a
     | payment could be confirmed on a file in any status at all, a rejected
     | one included. The amount was checked against the household's need and
     | the need survives a rejection, so the ceiling was positive and the
     | line was written.
     |
     | Approved and published are the decided ones, and a file whose
     | reassessment is due is kept here deliberately: the association is
     | already helping that household, and stopping its aid because a form
     | has come due would be a decision nobody asked for. Everything else is
     | refused — the ones not decided yet, the one refused, the one
     | suspended, the one graduated out of need, and the duplicate folded
     | into another file, which would otherwise be paid twice.
     */
    public const MAY_RECEIVE_MONEY = ['approved', 'published', 'needs_reassessment'];

    /*
     | T-484 — the endings after which the people on a file are free to be
     | registered on another: the file was closed, refused, graduated out of
     | need, or folded into its twin. A suspended file is not among them — it
     | can come back, and the child on it would then be counted twice.
     */
    public const FREES_ITS_PEOPLE = ['closed', 'rejected', 'graduated', 'merged'];

    /*
     | T-484 — «صفة صاحب الطلب». `in_need` is every file before this: the
     | applicant is one of the family the support is for. `minors_caretaker`
     | is the adult relative who holds the file and the wallet for orphaned
     | minors and receives on their behalf; whether they are themselves in
     | the need is their «معال» (T-482), not this.
     */
    public const APPLICANT_CAPACITIES = ['in_need', 'minors_caretaker'];

    public const CARETAKER = 'minors_caretaker';

    /** The age from which a person may hold a file and be paid. */
    public const ADULT_FROM = 18;

    public function receivesForMinors(): bool
    {
        return $this->applicant_capacity === self::CARETAKER;
    }

    /**
     * T-484 — «إثبات الرعاية أو الوصاية» is among the file's documents, and
     * is not one the checks turned away: a rejected upload (T-58) is kept
     * because nothing is erased, not because it proves anything. One still
     * waiting on the scanner counts; the approver opens it before signing.
     */
    public function hasGuardianshipProof(): bool
    {
        return $this->documents()
            ->where('kind', 'guardianship_proof')
            ->where('scan_status', '!=', Media::REJECTED)
            ->exists();
    }

    /** T-484 — known to be under 18. An unknown date of birth is not guessed. */
    public function applicantIsMinor(): bool
    {
        return $this->birth_date !== null
            && (int) $this->birth_date->diffInYears(now()) < self::ADULT_FROM;
    }

    /**
     * Whether the association may commit money on this file at all.
     *
     * T-484 — and to whom: every payment goes to the applicant's wallet, so
     * an applicant under 18 is not paid at any step (confirming the line,
     * gathering it, approving the order, the transfer). A birth date
     * corrected after a line was written is read again at each of them.
     */
    public function mayReceiveMoney(): bool
    {
        return in_array($this->status, self::MAY_RECEIVE_MONEY, true)
            && ! $this->applicantIsMinor();
    }

    /**
     * The eight categories zakat may be paid to, in the order of the verse.
     * A file is classified by choosing one of them; the reason is never typed
     * by hand, so the fund stays reportable and a free-text box does not turn
     * into a second account of the household.
     */
    /**
     * The survey's own «تصنيف الحالة». Added on 12 October for filtering, and
     * not a zakat category: فقير and مسكين are two of the eight channels, but
     * مرض and أرمل are not channels at all, so the two questions stay apart
     * and the zakat channel stays the management's own call.
     */
    /*
     | T-205 — «لازم يتم إظهار نوع الكفالة على الواجهة: كفالة يتيم أو أرملة
     | أو طالب علم», 1 November.
     |
     | Two of the three were already here, because this is the association's
     | own classification out of their dossier. «طالب علم» was not, and it is
     | theirs to add rather than ours to infer: a household may hold orphans,
     | a widow and a student at once, and which of the three a donor is being
     | asked to sponsor is a judgement, not a query.
     */
    public const CASE_CLASSIFICATIONS = [
        'poor', 'needy', 'orphan', 'widowed', 'student', 'illness', 'debtor', 'other',
    ];

    public const ZAKAT_CATEGORIES = [
        'poor', 'needy', 'workers', 'hearts', 'slaves', 'debtors', 'cause', 'wayfarer',
    ];

    protected $fillable = [
        /*
         | T-376 — «Idempotent by design», and it was not.
         |
         | `FieldFamilySync` writes `client_uuid` so that a push repeated
         | after a flaky connection returns the family it already made. The
         | column exists and the service passes it; the model never named it,
         | so mass assignment dropped it without a word and every family filed
         | from a telephone carried a null. The lookup that makes the push
         | idempotent then found nothing, and the delegate was answered «this
         | household is already on file F-123» by their own earlier push —
         | after which the device keeps a file it believes failed until the
         | seven days of T-348 sweep it away.
         */
        'client_uuid',
        'file_number', 'legacy_file_no', 'user_id', 'national_id_encrypted', 'national_id_hash', 'first_name', 'father_name',
        'family_name', 'phone_encrypted', 'region_id', 'association_id', 'marital_status', 'wallet_encrypted',
        'support_type', 'zakat_category', 'zakat_recommended', 'case_classifications', 'legacy_review_json', 'is_shareable', 'previous_aid_ar',
        // T-177 — the approver's own note on a file they are keeping.
        'management_note_ar',
        // T-69 — what the filled dossier of 12 October showed.
        'quarter_ar', 'declared_monthly_income',
        // T-301 — ما يحمله كلّ فرد في الأسرة, ومقدّم الطلب منهم.
        'dependent', 'has_documented_condition', 'unable_to_earn',
        // T-482 — «معال»: هل هو من الأسرة التي يُطلب لها الدعم.
        'counted_in_need',
        // T-496 — «معال» الزوج/ة المكتوب على صاحب الطلب.
        'spouse_counted_in_need',
        // T-484 — «صفة صاحب الطلب».
        'applicant_capacity',
        // T-299 — كيف غطّت الأسرة مصاريفها خلال آخر ثلاثين يومًا. وصفٌ لا حساب.
        'livelihood_means', 'livelihood_means_other_ar',
        'donor_visit_consent', 'donor_visit_consent_on',
        'privacy_policy_seen', 'privacy_consent', 'privacy_consent_on', 'privacy_policy_version',
        'declaration_on',
        // The association's own social survey, carried into the file.
        'gender', 'birth_date', 'town_ar', 'latitude', 'longitude', 'works', 'workplace_ar', 'work_income',
        // T-127 — يعمل | لا يعمل | يبحث عن عمل، وما يُسأل عند كل جواب.
        'work_status', 'profession_ar', 'sought_trade_ar', 'has_certificate',
        'certificate_ar', 'experience_years', 'can_teach_quran',
        // T-128 — الزوج أو الزوجة باسمه ورقمه، حتى إن كان متوفًّى.
        'spouse_name_ar', 'spouse_national_id_encrypted',
        // T-172 — وعمله, إن كان يعمل.
        'spouse_work_status', 'spouse_profession_ar', 'spouse_workplace_ar', 'spouse_work_income',
        'has_quran_memorizers', 'quran_memorizer_count', 'livelihood_proposal_ar',
        'proposal_skills_ar', 'proposal_cost', 'surveyed_by_ar', 'furnishing_ar',
        // T-100 — the two the survey asks and the file had no room for.
        'smokes', 'situation_ar',
        // T-106 — the one paragraph written for the donor rather than for
        // the committee, and the two columns that say who signed it off.
        'story_ar', 'story_approved_by', 'story_approved_at',
        'urgency_deadline_at', 'documented_debt', 'status', 'last_assessment_at', 'next_assessment_due_at', 'source',
        'merged_into_id', 'duplicate_review_flag', 'risk_reasons_json', 'approved_by', 'approved_at', 'reject_reason_ar',
        'field_verified_by', 'field_verified_at', 'endorsed_by', 'endorsed_at',
        'published_at', 'created_by',
    ];

    /**
     * The paragraph a donor may be shown, or nothing.
     *
     * T-106 — written, then approved, and withdrawn again by any edit. An
     * anonymised file has no story: the whole point of anonymising is that
     * the household stops being described.
     */
    public function approvedStory(): ?string
    {
        if ($this->isAnonymised() || $this->story_approved_at === null) {
            return null;
        }

        return filled($this->story_ar) ? $this->story_ar : null;
    }

    /** Who put their name to the family's story. */
    public function storyApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'story_approved_by');
    }

    /** The household's own account, which sees this file and no other. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function disbursements()
    {
        return $this->hasMany(Disbursement::class);
    }

    public function debts()
    {
        return $this->hasMany(Debt::class);
    }

    public function supportSources()
    {
        return $this->hasMany(SupportSource::class);
    }

    public function caregivers()
    {
        return $this->hasMany(Caregiver::class);
    }

    public function assets()
    {
        return $this->hasMany(Asset::class);
    }

    public function livestock()
    {
        return $this->hasMany(Livestock::class);
    }

    /** The family's own papers: identity, lease, medical report, debt paper. */
    public function documents()
    {
        return $this->morphMany(Media::class, 'owner', 'owner_type', 'owner_id');
    }

    protected $hidden = [
        'national_id_encrypted', 'national_id_hash', 'phone_encrypted', 'wallet_encrypted',
        // T-128 — a spouse's identity number is hers, not the file's heading.
        'spouse_national_id_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'is_shareable' => 'boolean',
            // The old system's researcher review, kept as an archive (T-63).
            'legacy_review_json' => 'array',
            // T-69 — «تصنيف الحالة» is a list: the filled dossier answers it
            // «فقيرة، يتيمة».
            'case_classifications' => 'array',
            'declared_monthly_income' => 'integer',
            'dependent' => 'boolean',
            'counted_in_need' => 'boolean',
            'spouse_counted_in_need' => 'boolean',
            'has_documented_condition' => 'boolean',
            'unable_to_earn' => 'boolean',
            // More than one way of getting through a month, because a
            // family that borrows also cuts back.
            'livelihood_means' => 'array',
            'work_income' => 'integer',
            'spouse_work_income' => 'integer',
            'donor_visit_consent' => 'boolean',
            'donor_visit_consent_on' => 'date',
            'zakat_recommended' => 'boolean',
            'privacy_policy_seen' => 'boolean',
            'privacy_consent' => 'boolean',
            'privacy_consent_on' => 'date',
            'declaration_on' => 'date',
            'birth_date' => 'date',
            // T-331 — the wizard step a half-filled study stopped at.
            'draft_step' => 'integer',
            'works' => 'boolean',
            'has_certificate' => 'boolean',
            'can_teach_quran' => 'boolean',
            'experience_years' => 'integer',
            'smokes' => 'boolean',
            'story_approved_at' => 'datetime',
            'has_quran_memorizers' => 'boolean',
            'national_id_encrypted' => 'encrypted',
            // T-128 — رقم الزوج أو الزوجة خاصّ كرقم صاحب الملف.
            'spouse_national_id_encrypted' => 'encrypted',
            'phone_encrypted' => 'encrypted',
            'wallet_encrypted' => 'encrypted',
            'last_assessment_at' => 'datetime',
            'next_assessment_due_at' => 'datetime',
            'anonymise_requested_at' => 'datetime',
            'anonymised_at' => 'datetime',
            'approved_at' => 'datetime',
            'field_verified_at' => 'datetime',
            'endorsed_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'urgency_deadline_at' => 'datetime',
            'documented_debt' => 'integer',
            'published_at' => 'datetime',
            'duplicate_review_flag' => 'boolean',
            // T-321 — which rule held this file, for whoever opens it.
            'risk_reasons_json' => 'array',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(HouseholdMember::class);
    }

    /** T-289 — amounts the association approved towards a named cost. */
    public function needAdditions(): HasMany
    {
        return $this->hasMany(NeedAddition::class);
    }

    /*
     | T-284 — how many people live here.
     |
     | The member rows are everybody but the applicant, who is the file
     | itself; and a row entered under «رب الأسرة» is the applicant written
     | twice. Four separate places used to answer this question with
     | `members()->count()`, and all four were short by one: the rent band,
     | the overcrowding band, the dependants ratio, and the need itself. So
     | the question is asked here and nowhere else.
     */
    public function countedMembers(): Collection
    {
        $members = $this->relationLoaded('members') ? $this->members : $this->members()->get();

        return $members->reject(fn (HouseholdMember $m) => $m->relation === 'head')->values();
    }

    /*
     | T-482 — «وفي حال إطفائها لا يتم احتسابه من ضمن الأسرة من بحاجة دعم»,
     | 15 December.
     |
     | Two different questions now, where T-284 had one. How many people
     | live in these rooms is everybody, and only the overcrowding band asks
     | it. How many people the support is for is everybody the researcher
     | left «معال» ON, the applicant included while theirs is ON — the need,
     | the rent band, the score's people and the donor's counts ask that.
     |
     | A person whose answer was never written (a model not yet read back
     | after its insert) is ON, which is what the column's default says.
     */
    public function membersInNeed(): Collection
    {
        return $this->countedMembers()
            ->filter(fn (HouseholdMember $m) => $m->counted_in_need ?? true)
            ->values();
    }

    public function applicantInNeed(): bool
    {
        return $this->counted_in_need ?? true;
    }

    /*
     | T-496 — «لازم بمجرد ما يتم اختيار متزوج أو متزوجة يتم احتسابه مباشرة
     | من ضمن المعالين، ويتم حساب مبلغ له», 19 December.
     |
     | The spouse is written on the applicant (T-128, T-172), not as a member
     | row, so nothing priced them unless the researcher also added a row.
     | While the file says «متزوج», the spouse is a person of the household
     | on their own. A member row under «زوج/ة» is the same person written
     | there, and then that row is the spouse — never both. A widowhood or a
     | divorce names a spouse who is not in the house.
     */
    public function spouseOnFile(): bool
    {
        return $this->marital_status === 'married'
            && ! $this->countedMembers()->contains(
                fn (HouseholdMember $m) => $m->relation === DependencyRules::SPOUSE
            );
    }

    /** T-496 — and only while their «معال» is ON. */
    public function spouseInNeed(): bool
    {
        return $this->spouseOnFile() && ($this->spouse_counted_in_need ?? true);
    }

    /*
     | T-496 — no date of birth is asked of the spouse on the file, so they
     | take the applicant's age for their class and for earning: an elderly
     | applicant's spouse is elderly by the same rule a member row is
     | (DependencyRules::personClass), priced in the elderly class and a
     | dependant as an elderly member row is. Otherwise they are of working
     | age. A member row under «زوج/ة» carries its own age and replaces them.
     */
    public function spouseIsElderly(): bool
    {
        return $this->birth_date !== null
            && DependencyRules::personClass(
                (int) $this->birth_date->diffInYears(now()),
                DependencyRules::SPOUSE,
            ) === 'elderly';
    }

    /**
     * T-496 — the money class they are priced in: the elderly class for an
     * elderly applicant's spouse, otherwise the wife class for a man's wife
     * and the adult class for a woman's husband.
     */
    public function spouseClass(): string
    {
        if ($this->spouseIsElderly()) {
            return 'elderly';
        }

        return $this->gender === 'female' ? 'adult' : 'wife';
    }

    /** The family the support is for. */
    public function householdSize(): int
    {
        return $this->membersInNeed()->count()
            + ($this->applicantInNeed() ? 1 : 0)
            + ($this->spouseInNeed() ? 1 : 0);
    }

    /**
     * Everybody living in the house, whatever their «معال» says (T-482).
     * T-496 — the spouse on the file among them, ON or OFF.
     */
    public function residentCount(): int
    {
        return $this->countedMembers()->count() + 1 + ($this->spouseOnFile() ? 1 : 0);
    }

    /**
     * T-301 — «أن يُعامل مقدم الطلب كفرد من أفراد الأسرة في جميع المعادلات»,
     * 12 November.
     *
     * Everybody the household is made of, the applicant among them, each
     * carrying the same four answers: which money class they fall in,
     * whether they are a dependant, whether a documented condition keeps them
     * from earning, and what their own work pays.
     *
     * The engine used to read `members` and then make an exception for the
     * applicant in one place and forget them in two others. So the result of
     * a study depended on which member of a household had been written as its
     * applicant, which is the thing the association asked us to end.
     *
     * A member row written under «ربّ الأسرة» is the applicant a second time
     * and is left out, exactly as it is left out of the pricing.
     *
     * @return Collection<int,object>
     */
    /** T-305 — what each person who worked this file said about their tie to it. */
    public function conflictDisclosures(): HasMany
    {
        return $this->hasMany(ConflictDisclosure::class);
    }

    public function people(): Collection
    {
        $applicant = (object) [
            'is_applicant' => true,
            'relation' => 'head',
            'is_orphan' => false,
            'person_class' => $this->birth_date === null
                ? null
                : DependencyRules::personClass(
                    (int) $this->birth_date->diffInYears(now()),
                    'head',
                ),
            'dependent' => (bool) $this->dependent,
            'unable_to_earn' => (bool) $this->unable_to_earn,
            'work_income' => (int) $this->work_income,
        ];

        // T-496 — the spouse written on the applicant, as a person of the
        // household, of the applicant's age (spouseIsElderly): an elderly
        // spouse is a dependant as an elderly member row is (T-482), and
        // otherwise not; no documented condition is recorded for them.
        $spouseAge = $this->birth_date === null ? null : (int) $this->birth_date->diffInYears(now());
        $spouse = (object) [
            'is_applicant' => false,
            'relation' => DependencyRules::SPOUSE,
            'is_orphan' => false,
            'person_class' => $this->spouseClass(),
            'dependent' => $this->spouseIsElderly()
                && DependencyRules::isDependent($spouseAge, isStudent: false, hasOwnIncome: false),
            'unable_to_earn' => DependencyRules::isUnableToEarn(false),
            'work_income' => (int) $this->spouse_work_income,
        ];

        // T-482 — only the family the support is for.
        return $this->membersInNeed()
            ->map(fn (HouseholdMember $m) => (object) [
                'is_applicant' => false,
                'relation' => $m->relation,
                // T-484 — the orphans factor reads the mark, not the kinship.
                'is_orphan' => (bool) $m->is_orphan,
                'person_class' => $m->person_class,
                'dependent' => (bool) $m->dependent,
                'unable_to_earn' => (bool) $m->unable_to_earn,
                'work_income' => (int) $m->work_income,
            ])
            ->when($this->spouseInNeed(), fn (Collection $people) => $people->prepend($spouse))
            ->when($this->applicantInNeed(), fn (Collection $people) => $people->prepend($applicant))
            ->values();
    }

    /**
     * T-245 — the orphans on this file a donor may still sponsor.
     *
     * «إذا كانت الأسرة تضم 4 أيتام، و3 منهم متاحين للكفالة», 3 November.
     * Available is read off the file rather than marked by hand: an orphan
     * is available while no live sponsorship names them. So the count falls
     * of its own accord as donors take them, and rises again if one lapses.
     */
    public function orphansAvailableForSponsorship(): HasMany
    {
        return $this->members()
            ->where('is_orphan', true)
            ->whereDoesntHave('sponsorships', fn ($query) => $query->where('status', 'active'))
            ->orderBy('id');
    }

    /** T-249 — the graduation studies raised on this file. */
    public function graduationRequests(): HasMany
    {
        return $this->hasMany(GraduationRequest::class);
    }

    /** T-239 — the requests to reopen this file, decided and undecided. */
    public function reopenRequests(): HasMany
    {
        return $this->hasMany(CaseReopenRequest::class);
    }

    public function incomes(): HasMany
    {
        return $this->hasMany(Income::class);
    }

    public function housing(): HasOne
    {
        return $this->hasOne(Housing::class);
    }

    /**
     * The association this family belongs to, if any. An association is a user
     * row with the `association` role, as `users.association_id` already
     * assumes. A family a delegate opened has none.
     */
    /** Who signed the file off in the field, and who endorsed it after them. */
    public function fieldVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'field_verified_by');
    }

    public function endorser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'endorsed_by');
    }

    public function association(): BelongsTo
    {
        return $this->belongsTo(User::class, 'association_id');
    }

    public function healthRecords(): HasMany
    {
        return $this->hasMany(HealthRecord::class);
    }

    /** T-145 — the household's askings for the health path. */
    public function referralRequests(): HasMany
    {
        return $this->hasMany(ReferralRequest::class);
    }

    /** The health path's cards issued to the household. */
    public function referrals(): HasMany
    {
        return $this->hasMany(Referral::class);
    }

    /**
     * T-448 — a file on the health path: it carries a health record, an
     * asking for the path, or a card issued from it. What the health path's
     * own accounts open, and nothing else.
     */
    public function scopeOnHealthPath(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereHas('healthRecords')
            ->orWhereHas('referralRequests')
            ->orWhereHas('referrals'));
    }

    public function isOnHealthPath(): bool
    {
        return $this->healthRecords()->exists()
            || $this->referralRequests()->exists()
            || $this->referrals()->exists();
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(DonationAllocation::class);
    }

    public function basketItems(): HasMany
    {
        return $this->hasMany(BasketItem::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    public function sponsorships(): HasMany
    {
        return $this->hasMany(Sponsorship::class);
    }

    public function jobProfile(): HasOne
    {
        return $this->hasOne(JobProfile::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    public function currentAssessment(): ?Assessment
    {
        // Honour an eager-loaded relation. Lists rank every published family and
        // ask each one for its assessment, so querying here regardless turned a
        // single `with('assessments')` into one query per family.
        if ($this->relationLoaded('assessments')) {
            return $this->assessments
                ->where('status', 'approved')
                ->sortByDesc('id')
                ->first();
        }

        return $this->assessments()->where('status', 'approved')->latest('id')->first();
    }

    public function scopePublished($query)
    {
        // Qualified: the donor list joins the assessments table, which carries
        // a `status` of its own, and an unqualified column there is ambiguous.
        return $query->where($this->getTable().'.status', 'published');
    }

    /**
     * T-69 — whether a donor may be sent to this family at all.
     *
     * The dossier asks the family directly, and the answer is theirs. No
     * answer is not a yes: a visit goes ahead only on a recorded agreement.
     */
    public function acceptsDonorVisit(): bool
    {
        return $this->donor_visit_consent === true;
    }

    /**
     * Whether the privacy consent on this file actually stands up.
     *
     * Their own sample answers «اطلاع على سياسة الخصوصية: لا» and «الموافقة
     * على سياسة الخصوصية: نعم» — a consent to a text nobody read. That is
     * recorded as it was given, because refusing the row would lose the
     * family; it is reported here instead, so it can be gone back over.
     */
    public function privacyConsentIsSound(): bool
    {
        return $this->privacy_consent === true && $this->privacy_policy_seen === true;
    }

    public function privacyConsentContradicts(): bool
    {
        return $this->privacy_consent === true && $this->privacy_policy_seen === false;
    }

    /*
     | T-331 — a study whose form was never finished.
     |
     | Deliberately not a status: the file is a draft either way, and the
     | statuses are the association's own vocabulary. This says one narrower
     | thing — the delegate is still filling it in — and it is what keeps a
     | half-typed visit out of the queues that mean «ready for somebody».
     */
    public function isIncompleteDraft(): bool
    {
        return $this->draft_step !== null;
    }

    public function scopeStillBeingFilled(Builder $query): Builder
    {
        return $query->whereNotNull('draft_step');
    }

    public function scopeFormFinished(Builder $query): Builder
    {
        return $query->whereNull('draft_step');
    }

    /*
     | T-470 — «ونحتاج معرفة مدة بقاء الملفات في كل حالة وإظهار الملفات
     | المتأخرة», 15 December.
     |
     | Nothing said when a file entered the status it is in. The delegate's
     | sign-off has its own column and the other waiting statuses had none, so
     | the follow-up page measured a draft, a visit and a file sent back all
     | from the day the file was opened.
     |
     | Written here, on the attribute, rather than in a `saving` listener: a
     | listener is skipped by saveQuietly, and this has to hold on every path
     | that writes a status. Only a real change moves it; writing the status
     | the file already has does not restart its clock.
     */
    public function setStatusAttribute(?string $value): void
    {
        if ($value !== ($this->attributes['status'] ?? null)) {
            $this->attributes['status_changed_at'] = $this->fromDateTime($this->freshTimestamp());
        }

        $this->attributes['status'] = $value;
    }

    /** When the file entered its present status; a file older than the column, from its opening. */
    public function statusSince(): ?Carbon
    {
        return $this->status_changed_at ?? $this->created_at;
    }

    /** T-65 — the personal data is gone; the record and its history are not. */
    public function isAnonymised(): bool
    {
        return $this->anonymised_at !== null;
    }

    /*
     | T-59 (PAY-05) — where the family's money is sent is not edited in place
     | on a live file.
     |
     | The association's own path for an edit after approval is a change
     | request that somebody else approves, and the machinery was already
     | there; nothing forced the wallet through it, so a single account with
     | panel access could redirect a family's payments and the only trace
     | would be the audit row. This is the guard rather than a form rule,
     | because a form rule is one screen and this has to hold on every path:
     | the panel, the API and a console command alike.
     */
    private static bool $applyingApprovedChange = false;

    /** Opened only by CaseService while it applies a change a reviewer approved. */
    public static function applyingApprovedChange(callable $apply): mixed
    {
        self::$applyingApprovedChange = true;

        try {
            return $apply();
        } finally {
            self::$applyingApprovedChange = false;
        }
    }

    protected static function booted(): void
    {
        static::updating(function (self $case) {
            if (self::$applyingApprovedChange) {
                return;
            }

            if (! $case->isDirty(ChangeRequest::PAYMENT_FIELDS)) {
                return;
            }

            // A file still being built is edited freely; it is a live file
            // whose payments are already flowing that needs the second pair
            // of eyes.
            if (! in_array($case->getOriginal('status'), ChangeRequest::LIVE_STATUSES, true)) {
                return;
            }

            throw new \RuntimeException(__('sanabel.cases.payment_change_needs_approval'));
        });

        /*
         | T-484 — the approval was the verification of a caretaker, and on a
         | live file there is no approval left to come. So a file already
         | being paid becomes a caretaker's only with the proof of care on it
         | — the desk files the paper before the row (EditBeneficiary), and a
         | change request is checked when it is approved (approveChange).
         */
        static::updating(function (self $case) {
            if (self::$applyingApprovedChange
                || ! $case->isDirty('applicant_capacity')
                || ! $case->receivesForMinors()
                || ! in_array($case->getOriginal('status'), ChangeRequest::LIVE_STATUSES, true)) {
                return;
            }

            if (! $case->hasGuardianshipProof()) {
                throw new \RuntimeException(__('sanabel.cases.caretaker_proof_before_change'));
            }
        });

        /*
         | T-73 — the zakat channel is the management's decision, by their
         | answer of 13 October. The researcher records a recommendation in
         | `zakat_recommended`; the channel itself is signed by an account that
         | may approve a file, and by nobody else.
         |
         | On the model rather than on the screen, so the rule holds through
         | the panel, the API and the console alike. With no signed-in user
         | there is nobody to check — a seeder, an import or a console command —
         | and the rule does not apply.
         */
        $decision = function (self $case) {
            if (! $case->isDirty('zakat_category') || ! auth()->hasUser()) {
                return;
            }

            if (! auth()->user()->can_('approve_case')) {
                throw new \RuntimeException(__('sanabel.zakat.decision_is_managements'));
            }
        };

        static::creating($decision);
        static::updating($decision);

        /*
         | T-106 — the story is approved, not merely written.
         |
         | Any edit to the paragraph takes the approval off it, so that an
         | approval always names the words that were read. Without this, a
         | sentence could be signed off and then rewritten into anything at
         | all, and the signature would still be sitting under it.
         |
         | The approval columns themselves are exempt: setting them is the
         | act of approving.
         */
        static::updating(function (self $case) {
            if ($case->isDirty('story_ar') && ! $case->isDirty('story_approved_at')) {
                $case->story_approved_by = null;
                $case->story_approved_at = null;
            }
        });

        /*
         | T-74 — consent, by their decision of 13 October: «موافق ولا يوجد لا،
         | في حال غير موافق ما يدخل للنظام، ونعتمد انها ما تفتح الا بعد
         | الاطلاع عليها».
         |
         | So two refusals where there used to be a notice. Consent cannot be
         | recorded for a policy nobody was shown, and a file cannot leave
         | draft without both. A draft is still filled in any order — the
         | consent step is not always the first one reached.
         |
         | With no signed-in user the rule does not apply: the old-system
         | import carries rows exactly as the old forms were filled, including
         | the association's own dossier that says «الاطلاع: لا» beside
         | «الموافقة: نعم». Those rows keep the review notice; refusing them
         | would lose the family rather than fix the form.
         */
        $consent = function (self $case) {
            if (! auth()->hasUser()) {
                return;
            }

            if ($case->privacy_consent === true && $case->privacy_policy_seen !== true) {
                throw new \RuntimeException(__('sanabel.beneficiary.privacy_needs_seen_first'));
            }

            $leavingDraft = $case->isDirty('status')
                && $case->getOriginal('status') === 'draft'
                && $case->status !== 'draft';

            /*
             | T-352 — and a file that never was a draft.
             |
             | This guard was written for the desk, where every study begins at
             | `draft` and the consents are answered before it may leave. The
             | field application of T-351 does not: a delegate standing in the
             | house has already verified what they filled in, so the file
             | arrives at `verified` and was never a draft at all. On a new
             | record `getOriginal('status')` is null, so `$leavingDraft` was
             | false and the consents were never asked for.
             |
             | A family's permission to be in this system is not a property of
             | which screen filed them.
             */
            $bornPastDraft = ! $case->exists && ($case->status ?? 'draft') !== 'draft';

            if (($leavingDraft || $bornPastDraft)
                && ! ($case->privacy_consent === true && $case->privacy_policy_seen === true)) {
                throw new \RuntimeException(__('sanabel.beneficiary.privacy_consent_required'));
            }
        };

        static::creating($consent);
        static::updating($consent);

        /*
         | T-127 — «هل يعمل» now has three answers, and `works` has two.
         |
         | The masked card and the change-request allowlist both read the
         | boolean, so it is kept in step here rather than at the one screen
         | that happens to write it: a file that arrives through the offline
         | sync or an import says the same thing as one typed in the panel.
         | «يبحث عن عمل» is not work.
         */
        static::saving(function (self $case) {
            if ($case->isDirty('work_status') && $case->work_status !== null) {
                $case->works = $case->work_status === 'yes';
            }
        });

        /*
         | T-424 — «كثافة تعديلات». On the model, so the panel, the API, the
         | field sync and an applied change request are all counted. After
         | the write, and after the Auditable trait's own row for it (trait
         | listeners register before this one), so the edit being made is
         | among those counted. It only ever raises a flag.
         */
        static::updated(fn (self $case) => app(DuplicateService::class)->flagEditDensity($case));
    }

    /** sha256 of the normalised national id — rule 11, exact match blocks a second file. */
    /**
     * T-191 — «SWA-0001: أرقام الملفات التي سنعتمدها», 29 October.
     *
     * It was `F-26-000045` — a letter, the year, and six digits — written out
     * twice, once in the form's default and once in the API that opens a file
     * from the field app. Two copies of a numbering scheme is one more than a
     * numbering scheme can survive, so the association's new one lives here
     * and both call it.
     *
     * Four digits because that is what they wrote; `str_pad` only pads, so the
     * ten thousandth file is `SWA-10000` rather than a collision.
     *
     * T-378 — and it reads the file numbers, not the row ids.
     *
     * It used to answer `max(id) + 1`, which is the same thing only while
     * every file was numbered by this method in the order it was created.
     * They are not: the number is a box anybody may type, and on 6 December
     * the live register held fifty-seven files whose highest number was
     * SWA-0060 while the ids reached 57. So it offered SWA-0058, and two
     * files later it would have offered SWA-0060 — which exists. The clerk
     * would have been refused by the unique index with a validation message
     * about a field they never touched.
     *
     * So: the highest number any file actually holds, plus one, and then past
     * anything already taken. Hand-typed numbers that are not of this shape —
     * `SWA -0005`, `SR0000096`, `2`, all of them real — are read for their
     * digits where they have them and ignored where they do not, because a
     * generator that trips over them is a generator that stops working the
     * first time somebody types in a hurry.
     */
    public static function nextFileNumber(): string
    {
        /*
         | One column, every row including the trashed: a soft-deleted file
         | still holds its number against the unique index, so a number freed
         | by deletion is not free at all.
         */
        $taken = static::withoutGlobalScopes()
            ->whereNotNull('file_number')
            ->pluck('file_number');

        $highest = 0;

        foreach ($taken as $number) {
            // «SWA -0005» is real: the space fell between the letters and the
            // dash, so both are optional and either may be padded.
            if (preg_match('/^SWA\s*-?\s*(\d+)$/i', trim((string) $number), $m)) {
                $highest = max($highest, (int) $m[1]);
            }
        }

        $held = $taken->map(fn ($n) => trim((string) $n))->flip();
        $next = $highest + 1;

        // Past anything a hand already wrote there. It terminates: `$next`
        // only climbs, and the register is finite.
        while ($held->has($candidate = 'SWA-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT))) {
            $next++;
        }

        return $candidate;
    }

    /**
     * T-483 — «ضروري نحتاج امكانية البحث برقم الملف في الحالات و الكفالات،
     * و الفزعات», 15 December, with a telephone's picture of «رقم الملف
     * SWA-0051».
     *
     * What a visitor typed, made comparable: Arabic-Indic and Persian digits
     * become Latin ones, every space and invisible mark goes (a number copied
     * off a telephone carries direction marks), and the case is dropped.
     * Capped, because nothing longer is a file number and the term is part
     * of a cache key.
     */
    public static function normaliseFileSearch(mixed $term): string
    {
        if (! is_string($term) && ! is_int($term)) {
            return '';
        }

        $term = strtr((string) $term, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        $term = (string) preg_replace('/[\s\p{Cf}]+/u', '', $term);

        return mb_substr(mb_strtolower($term), 0, 40);
    }

    /**
     * Whether a stored file number answers a normalised search term.
     *
     * The whole number answers exactly («swa-0051»). Digits alone answer the
     * file whose closing digits are that number, whatever the prefix and the
     * padding: «51», «0051» and «٥١» all find SWA-0051, and the hand-typed
     * numbers T-378 found in the register («SR0000096», «SWA -0005») are read
     * the same way. Done here rather than in SQL, so both engines agree.
     */
    public static function fileNumberMatches(?string $stored, string $term): bool
    {
        if ($term === '' || blank($stored)) {
            return false;
        }

        $stored = static::normaliseFileSearch($stored);

        if (! ctype_digit($term)) {
            // A telephone keyboard hides the dash: «swa 0051», «swa0051» and
            // «swa–0051» are the same number as «swa-0051».
            $bare = fn (string $s) => (string) preg_replace('/[^\p{L}\d]+/u', '', $s);

            return $bare($term) !== '' && $bare($stored) === $bare($term);
        }

        return preg_match('/(\d+)$/', $stored, $m) === 1
            && (ltrim($m[1], '0') ?: '0') === (ltrim($term, '0') ?: '0');
    }

    public static function hashNationalId(string $nationalId): string
    {
        $normalised = preg_replace('/\D+/', '', $nationalId) ?: $nationalId;

        return hash_hmac('sha256', $normalised, (string) config('app.key'));
    }
}
