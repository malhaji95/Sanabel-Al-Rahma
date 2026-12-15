<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Append-only. The application exposes no update or delete route. */
class AuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'audit_log';

    protected $fillable = [
        'actor_id', 'actor_role', 'action', 'entity_type', 'entity_id', 'before_json', 'after_json', 'created_at',
        // T-360 — and the half that makes a record of a read worth keeping.
        'ip', 'user_agent', 'request_id', 'result', 'reason_ar', 'risk',
    ];

    /*
     | T-360 — the lines an auditor is looking for.
     |
     | Not a new taxonomy of risk: every action named here is one this system
     | already treats as exceptional somewhere else, and this is the list of
     | them in one place rather than a judgement made afresh per row.
     |
     |   read                    — a family's own file, opened in full (T-360)
     |   read_by_national_id     — the coordination desk's one question
     |   exported                — a table carried out of the system (T-360)
     |   break_glass_used        — a key the role does not hold (T-356)
     |   legal_hold_placed/…     — the law overruling an erasure (T-357)
     |   anonymised              — the erasure itself (T-75)
     |   downloaded              — a private paper handed out (T-477), as
     |                             `read` is for a family's own
     |
     | `uploaded` (T-477) is not here: a paper coming in is the ordinary work
     | of every desk, and the risk is in what leaves.
     */
    public const HIGH_RISK_ACTIONS = [
        'read', 'read_by_national_id', 'exported', 'downloaded',
        'break_glass_used', 'legal_hold_placed', 'legal_hold_released',
        'anonymised',
    ];

    /**
     * The id every row written during one request shares.
     *
     * A single read tells an auditor nothing; two hundred from one address
     * in one hour is the whole signal, and this is what joins them.
     */
    private static ?string $requestId = null;

    public static function requestId(): string
    {
        return self::$requestId ??= (string) Str::uuid();
    }

    /** Between requests, between queued jobs, and between tests. */
    public static function forgetRequestId(): void
    {
        self::$requestId = null;
    }

    protected $casts = [
        'before_json' => 'array',
        'after_json' => 'array',
        'created_at' => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /*
     | T-426 — «تسلسل كامل لملف»: what a family's file is made of, for the log.
     |
     | Every model that writes audit rows and carries `beneficiary_id`, checked
     | against the tables. Wider than AnonymiseService's lists, which are what
     | an erasure blanks, not what a file's story is. Left out on purpose: the
     | donation rows (the donor's record; the allocation to the family is in),
     | the papers that hang off a child record rather than the file, and the
     | complaints, which reach a family only through an account.
     */
    public const FILE_PARTS = [
        HouseholdMember::class, Housing::class, HealthRecord::class, Debt::class,
        SupportSource::class, Caregiver::class, Asset::class, Livestock::class,
        Income::class, Visit::class, Assessment::class, NeedAddition::class,
        Delivery::class, Disbursement::class, DonationAllocation::class,
        Sponsorship::class, Referral::class, ReferralRequest::class, JobProfile::class,
        ChangeRequest::class, ConflictDisclosure::class, ConflictWaiver::class,
        GraduationRequest::class, CaseReopenRequest::class, Post::class, Campaign::class,
    ];

    /**
     * Every row about one family's file, its parts and its own papers.
     *
     * One statement, and it only reads. The parts are found without their
     * global scopes, so an archived member or an anonymised visit still
     * brings its rows with it.
     */
    public function scopeOfFile(Builder $query, Beneficiary $file): Builder
    {
        return $query->where(function (Builder $q) use ($file) {
            $q->where(fn (Builder $x) => $x
                ->where('entity_type', Beneficiary::class)
                ->where('entity_id', $file->getKey()));

            $q->orWhere(fn (Builder $x) => $x
                ->where('entity_type', Media::class)
                ->whereIn('entity_id', Media::withoutGlobalScopes()
                    ->where('owner_type', Beneficiary::class)
                    ->where('owner_id', $file->getKey())
                    ->select('id')));

            foreach (self::FILE_PARTS as $part) {
                $q->orWhere(fn (Builder $x) => $x
                    ->where('entity_type', $part)
                    ->whereIn('entity_id', $part::withoutGlobalScopes()
                        ->where('beneficiary_id', $file->getKey())
                        ->select('id')));
            }
        });
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->created_at ??= now();

            /*
             | T-360 — where from, with what, and in which request.
             |
             | Filled here and not by the caller, so that no path anywhere in
             | the application can write an audit row without them — including
             | the ones written before this task and the ones written after.
             */
            $request = request();

            $m->ip ??= $request?->ip();
            $m->user_agent ??= $request
                ? mb_substr((string) $request->userAgent(), 0, 255)
                : null;
            $m->request_id ??= self::requestId();
            $m->result ??= 'allowed';
            $m->risk ??= in_array($m->action, self::HIGH_RISK_ACTIONS, true) ? 'high' : 'normal';
        });
        static::updating(fn () => throw new \RuntimeException('audit_log is append-only'));
        static::deleting(fn () => throw new \RuntimeException('audit_log is append-only'));
    }
}
