<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use App\Services\DependencyRules;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChangeRequest extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    /** Editing any of these after approval forces a recompute. */
    public const MATERIAL_FIELDS = [
        'region_id', 'support_type', 'monthly_rent', 'habitable_rooms', 'safety_band',
        // T-482 — `dependent` is not here: no request names it any more, and
        // approving a change that moves it computes a new assessment anyway
        // (CaseService::approveChange).
        'services_band', 'eviction_band', 'housing_type', 'person_class',
        'unable_to_earn', 'amount', 'is_stable', 'severity_band', 'economic_impact_band',
        'care_burden_band', 'monthly_medical_cost',
        // T-482 — «معال»: who the need is computed for.
        'counted_in_need',
        // T-496 — the spouse of a married applicant is priced: their
        // «معال», and the marital status that makes them one of the family.
        'spouse_counted_in_need', 'marital_status',
        // and the applicant's gender, which prices that spouse as a wife
        // or as an adult.
        'gender',
    ];

    /**
     * T-59 (PAY-05) — where the family's money is sent.
     *
     * A live file's payment details are not edited in place: the change is
     * raised, and somebody other than the person who raised it approves it.
     * One field today, so it is a list rather than a column: the association
     * decided on 29 September that a donor never pays a family directly, so
     * the wallet is the only payment detail the file carries.
     */
    public const PAYMENT_FIELDS = ['wallet_encrypted'];

    /** Statuses at which a file is live and its payment details are locked. */
    public const LIVE_STATUSES = ['approved', 'published', 'needs_reassessment', 'suspended'];

    /**
     * T-61 (AUTH-03) — the fields a change request may name at all.
     *
     * The payload used to be any array at all, and an approved one is filled
     * straight into the model. Beneficiary's fillable list carries the columns
     * that record who decided what and when, so a request whose stated reason
     * was "a phone number" could carry status, approved_by and published_at
     * and take a draft file straight to published — past the delegate, past
     * the area supervisor, past management. Two people are needed to do it
     * (T-59), but the second was reading a reason, not a JSON payload.
     *
     * An allowlist rather than a list of columns to block: a column nobody
     * thought of is then refused instead of permitted, and a legitimate field
     * that is missing fails loudly, naming itself, as a one-line data change.
     *
     * The decision columns are deliberately absent: status, approved_by,
     * approved_at, published_at, field_verified_*, endorsed_*, reject_reason_ar,
     * merged_into_id, duplicate_review_flag, national_id_hash, user_id and
     * created_by. Each of those is written by the service that owns the step.
     */
    public const CHANGEABLE_FIELDS = [
        // The family's own description.
        'first_name', 'father_name', 'family_name', 'phone_encrypted', 'marital_status',
        'association_id', 'zakat_recommended', 'case_classifications', 'is_shareable', 'previous_aid_ar',
        // T-302 — documented_debt لم يعد يُدخَل: الدرجةُ تقرأ صفوف الديون.
        'legacy_file_no', 'urgency_deadline_at',
        // Its social survey.
        'gender', 'birth_date', 'town_ar', 'quarter_ar', 'latitude', 'longitude', 'works', 'workplace_ar', 'work_income',
        'declared_monthly_income',
        // T-299 — ما تقوله الأسرة عن معيشتها الفعلية يُصحَّح كما يُصحَّح
        // ما تقوله عن دخلها, لا بفتح الملفّ من جديد.
        'livelihood_means', 'livelihood_means_other_ar',
        // T-301 — ما يحمله مقدّم الطلب كفرد, يُصحَّح كما يُصحَّح غيره.
        // T-482 — إلا dependent: تكتبه القواعد من العمر والدخل, ولا يُكتب بيد.
        'has_documented_condition', 'unable_to_earn',
        // T-482 — «معال» on the applicant, corrected like the rest of them.
        'counted_in_need',
        // T-484 — «صفة صاحب الطلب»; to the caretaker only with the proof of
        // care on the file (CaseService::approveChange).
        'applicant_capacity',
        // T-127 — the three-valued answer and the questions behind it. A
        // breadwinner who finds work after approval is corrected this way.
        'work_status', 'profession_ar', 'sought_trade_ar', 'has_certificate', 'experience_years', 'can_teach_quran',
        // T-172 — and the same four about the spouse, for the same
        // reason: a husband who finds work after the file is approved
        // is corrected this way and not by reopening the file.
        'spouse_work_status', 'spouse_profession_ar', 'spouse_workplace_ar', 'spouse_work_income',
        /*
         | T-218 — «٩ صح», 1 November, answering a gap we reported rather
         | than one they found.
         |
         | T-172 added the spouse's work to this list and left the spouse's
         | own name and number off it, which they had never been on since
         | T-128. So a misspelt wife's name, or a digit wrong in her
         | identity number, could not be corrected on a live file at all —
         | not by a request, not by an edit. The association was asked and
         | said to add them.
         |
         | They go through the same two hands as everything else here: one
         | account raises the correction and another approves it. And the
         | number is encrypted at rest like the file-holder's own, so the
         | request carries a value nobody reads off the database.
         |
         | That last sentence was written here before it was true: the
         | payload was a plain array until T-230 encrypted the column, so
         | for a time this comment described an encryption that did not
         | exist. It describes one now.
         */
        'spouse_name_ar', 'spouse_national_id_encrypted',
        // T-496 — «معال» on the spouse written on the applicant.
        'spouse_counted_in_need',
        // The four consents (T-69). A consent is a fact about what the
        // family agreed to, so correcting one goes the same way as
        // correcting anything else on a live file.
        'donor_visit_consent', 'donor_visit_consent_on', 'privacy_policy_seen',
        'privacy_consent', 'privacy_consent_on', 'privacy_policy_version', 'declaration_on',
        'has_quran_memorizers', 'quran_memorizer_count', 'livelihood_proposal_ar',
        'proposal_skills_ar', 'proposal_cost', 'surveyed_by_ar', 'furnishing_ar',
        // Housing.
        'housing_type', 'type_other_ar', 'monthly_rent', 'rent_period', 'habitable_rooms',
        'bathrooms', 'has_kitchen', 'safety_band', 'services_band', 'eviction_band',
        'landlord_name_ar', 'landlord_phone_encrypted',
        // An income.
        'source_type', 'amount', 'is_stable', 'recurrence',
        // A member of the household.
        'name_ar', 'relation', 'relation_other_ar', 'birth_year', 'spouse_name_ar',
        'occupation', 'school_grade_ar', 'is_quran_memorizer', 'certificate_ar', 'skills_ar',
        // T-129 — what each status asks about itself.
        'school_stage', 'sought_trade_ar', 'has_certificate', 'experience_years',
        'can_teach_quran', 'pension_income', 'condition_description_ar',
        'is_student', 'has_documented_condition', 'notes_ar', 'national_id_encrypted',
        'is_orphan', 'spouse_national_id_encrypted',
        // T-482 — `dependent` is the rules' (CaseService::approveChange).
        'person_class', 'unable_to_earn',
        // T-482 — and on a member.
        'counted_in_need',
        // T-175 and T-176 — the shared names and the chronic illness.
        'family_name_ar', 'father_name_ar', 'mother_name_ar',
        'has_chronic_illness', 'chronic_illness_ar',
        // A health record.
        'severity_band', 'economic_impact_band', 'care_burden_band', 'monthly_medical_cost',
        'description_ar', 'ongoing_treatment', 'treatment_place_ar', 'medicines_ar',
        'doctor_name_ar', 'doctor_phone_encrypted',
        // What the family owns, as the researcher answered it (T-64).
        'necessity', 'necessity_reason_ar', 'is_exploited', 'has_control', 'belongs_to',
        'kind_other_ar', 'estimated_value',
        // Where the money is sent. Locked on a live file, and this is the path.
        'wallet_encrypted',
        // The two the engine reads, and the region the rates come from.
        'region_id', 'support_type',
    ];

    protected $fillable = [
        'entity_type', 'entity_id', 'beneficiary_id', 'payload_json', 'old_json', 'reason_ar', 'is_material',
        'requested_by', 'status', 'reviewed_by', 'reviewed_at', 'review_note_ar', 'created_by',
    ];

    /*
     | T-230 — encrypted at rest, both of them.
     |
     | The payload is the proposed new value of a changeable field, and that
     | list includes every encrypted column on the file: the telephone, the
     | identity number, the spouse's identity number, the wallet. Cast as a
     | plain array it put each of them in clear in a second place, while the
     | file itself encrypted them.
     |
     | The columns are text rather than json for this reason: an encrypted
     | cast writes a ciphertext string, and Postgres refuses that in a json
     | column.
     */
    protected $casts = [
        'payload_json' => 'encrypted:array',
        'old_json' => 'encrypted:array',
        'is_material' => 'boolean',
        'reviewed_at' => 'datetime',
    ];

    /**
     * T-230 — and out of the audit log, which is read by more people.
     *
     * Rule 10 is absolute: no identity number, name, telephone or wallet in
     * a log. The trait's list works by column name, and on this model the
     * column is called `payload_json` — so every change request written
     * since the first day put the whole payload into `after_json`, with
     * whatever personal value it carried. The column name told the
     * redaction nothing.
     *
     * Both columns go, not only the payload: `old_json` holds the same kind
     * of value, one version older.
     */
    protected function auditRedactedKeys(): array
    {
        return array_merge($this->auditRedacted, ['payload_json', 'old_json']);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    /**
     * T-496 — and a member's kinship changed to or from «زوجة»: a spouse
     * row replaces the spouse written on the file, so the need moves.
     * `$old` is what the target held before (the request's `old_json`).
     */
    public static function isMaterial(array $payload, array $old = []): bool
    {
        if (array_key_exists('relation', $payload)
            && in_array(DependencyRules::SPOUSE, [$payload['relation'], $old['relation'] ?? null], true)) {
            return true;
        }

        return (bool) array_intersect(array_keys($payload), self::MATERIAL_FIELDS);
    }

    public static function isPaymentChange(array $payload): bool
    {
        return (bool) array_intersect(array_keys($payload), self::PAYMENT_FIELDS);
    }

    public function touchesPaymentDetails(): bool
    {
        return self::isPaymentChange($this->payload_json ?? []);
    }

    /**
     * The fields in this payload that no change request may carry.
     *
     * @return array<int,string>
     */
    public static function fieldsNotChangeable(array $payload): array
    {
        return array_values(array_diff(array_keys($payload), self::CHANGEABLE_FIELDS));
    }
}
