<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Complaint extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    /**
     * T-257 — the kinds their contact page offers, which are theirs and not
     * ours. The first four were here already.
     */
    public const CATEGORIES = [
        'service', 'delegate', 'payment', 'other',
        'inquiry', 'technical', 'suggestion', 'partnership', 'volunteering', 'confidential',
        // T-486 — an ambassador's objection to their points (V4.1 §14), filed
        // from the ambassador's own page, never offered on the contact desk.
        'ambassador_points',
    ];

    /** T-486 — the kind an ambassador files against their own points. */
    public const AMBASSADOR_POINTS_CATEGORY = 'ambassador_points';

    /** The one kind that is also a wall: see `is_confidential`. */
    public const CONFIDENTIAL_CATEGORY = 'confidential';

    /*
     | T-497 — «تم رفع تذكرة شكوى بلاغ سري، وهي الشكوى أصلاً على المدير
     | التنفيذي», 19 December. The contact desk had no way to say who a
     | complaint is about, so a report on the executive director reached the
     | executive director: he holds both confidential keys. A visitor does not
     | know the staff by name and the desk does not list them, so the reporter
     | names an office; ComplaintService::file writes its holder into
     | `against_user_id`, the column every wall already reads (T-416, T-422).
     */
    public const NAMEABLE_OFFICES = ['executive_director', 'deputy_executive_director'];

    /**
     * T-257 — their six, mapped onto the four that existed plus the two
     * that did not. «مسندة» is their «قيد المراجعة»: a ticket somebody is
     * holding.
     */
    public const STATUSES = [
        'new', 'assigned', 'in_progress', 'awaiting_reporter', 'resolved', 'closed',
    ];

    /** Statuses at which a ticket is still somebody's to answer. */
    public const OPEN_STATUSES = ['new', 'assigned', 'in_progress', 'awaiting_reporter'];

    /** T-427 — statuses at which somebody is holding the ticket, so somebody must be named. */
    public const HELD_STATUSES = ['assigned', 'in_progress', 'awaiting_reporter'];

    /** T-427 — statuses that are a decision, so the decision must be written. */
    public const DECIDED_STATUSES = ['resolved', 'closed'];

    /*
     | T-427 — where a ticket may go from where it is.
     |
     | The status was a free select and the model took any value, so a settled
     | ticket could be clicked back to «in progress» and its answer rewritten
     | with nothing to say it had ever been settled. The phase-two text asks for
     | every transition to have a condition and an owner, and for unauthorised
     | jumps to be refused (آلة الحالة الكاملة … والشكاوى).
     |
     |   new               → anything forward; straight to resolved or closed
     |                        for a one-step answer, a duplicate or spam
     |   assigned          → in_progress, awaiting_reporter, resolved, closed
     |   in_progress       ↔ awaiting_reporter («معلومات إضافية»)
     |   resolved          → closed
     |   closed            — final
     |
     | A settled ticket is reopened only by an appeal (ComplaintService::appeal),
     | which the saving hook recognises by its own stamp. The conditions: a held
     | ticket names its holder, and a decision carries its text.
     */
    public const TRANSITIONS = [
        'new' => ['assigned', 'in_progress', 'awaiting_reporter', 'resolved', 'closed'],
        'assigned' => ['in_progress', 'awaiting_reporter', 'resolved', 'closed'],
        'in_progress' => ['awaiting_reporter', 'resolved', 'closed'],
        'awaiting_reporter' => ['in_progress', 'resolved', 'closed'],
        'resolved' => ['closed'],
        'closed' => [],
    ];

    protected $fillable = [
        'reference_no', 'submitted_by', 'subject_ar', 'body_ar', 'category', 'priority', 'against_user_id',
        'status', 'owner_id', 'resolution_ar', 'created_by',
        // T-257 — the visitor who has no account.
        'reporter_name_ar', 'reporter_phone_encrypted', 'reporter_phone_hash',
        'reporter_email', 'reporter_role', 'is_confidential', 'attachment_media_id',
        // T-319 — the appeal and the desk it came back from.
        'appealed_at', 'appeal_reason_ar', 'appealed_from_owner_id',
    ];

    protected $casts = [
        'reporter_phone_encrypted' => 'encrypted',
        'is_confidential' => 'boolean',
        'appealed_at' => 'datetime',
    ];

    protected $hidden = ['reporter_phone_encrypted', 'reporter_phone_hash'];

    /*
     | Rule 10 — a reporter's number never reaches the audit log either.
     |
     | T-427 — «حماية هوية المبلغ», nor their name or address. The panel shows
     | them to nobody, but the ticket's first audit row carried both in clear
     | to every reader of the log, the council and the oversight desk among
     | them, who may not act on a ticket at all. Nothing reads them back from
     | the log; the row keeps that they were given.
     |
     | T-497 — the edit page now shows them to the desk that acts on the
     | ticket (ComplaintService::reporterDetails); the log still does not.
     */
    protected function auditRedactedKeys(): array
    {
        return array_merge($this->auditRedacted, [
            'reporter_phone_encrypted', 'reporter_phone_hash',
            'reporter_name_ar', 'reporter_email',
        ]);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'attachment_media_id');
    }

    /** T-427 — «إجراءات تصحيحية»: what a decision left for somebody to do, by when. */
    public function correctiveActions(): HasMany
    {
        return $this->hasMany(CorrectiveAction::class)->orderBy('due_on');
    }

    /** T-427 — the statuses this ticket may be set to from where it stands, its own included. */
    public function reachableStatuses(): array
    {
        $from = $this->getOriginal('status') ?? 'new';

        return array_values(array_unique([$from, ...(self::TRANSITIONS[$from] ?? [])]));
    }

    /*
     | T-427 — «كل قرار واستئناف موثق».
     |
     | Already recorded: every save of a ticket writes an audit row with who,
     | when and the columns before and after, and that log cannot be changed
     | (AuditLog refuses an update or a delete). A second table of decisions
     | would be the same facts written twice. What was missing was a way to
     | read them: the log opens to few desks, and the ticket showed only its
     | latest answer, the earlier one overwritten.
     |
     | A row holds only the columns that changed, so a ticket resolved with an
     | answer typed in an earlier save has no text in its own row. Folding the
     | rows in order carries the text forward. Each entry: what, who, when, and
     | the words. An appeal is shown as the reporter's whoever pressed it, so
     | the history never names the account a reporter used.
     */
    /** @return Collection<int, array{kind:string, at:mixed, actor:?string, status:?string, text:?string}> */
    public function decisionHistory(): Collection
    {
        $state = [];
        $history = collect();

        $rows = $this->auditEntries()
            ->whereIn('action', ['created', 'updated'])
            ->with('actor')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $after = (array) $row->after_json;
            $state = array_merge($state, $after);

            if (filled($after['appealed_at'] ?? null)) {
                $history->push([
                    'kind' => 'appeal',
                    'at' => $row->created_at,
                    'actor' => null,
                    'status' => null,
                    'text' => $state['appeal_reason_ar'] ?? null,
                ]);

                continue;
            }

            if (in_array($state['status'] ?? null, self::DECIDED_STATUSES, true)
                && (array_key_exists('status', $after) || array_key_exists('resolution_ar', $after))) {
                $history->push([
                    'kind' => 'decision',
                    'at' => $row->created_at,
                    'actor' => $row->actor?->name,
                    'status' => $state['status'],
                    'text' => $state['resolution_ar'] ?? null,
                ]);
            }
        }

        return $history;
    }

    /**
     * T-257 — the reference a visitor is given and quotes back.
     *
     * The year and a running count inside it, like every other reference
     * here. Soft-deleted rows are counted, so a number is never handed out
     * twice.
     */
    public static function nextReference(): string
    {
        $year = now()->format('y');
        $count = static::withTrashed()->whereYear('created_at', now()->year)->count() + 1;

        return sprintf('CMP-%s-%05d', $year, $count);
    }

    /**
     * The same hash a donor's number gets: it lets a ticket be found by the
     * contact that opened it without reading the column back.
     */
    public static function hashContact(string $contact): string
    {
        $contact = trim($contact);
        $digits = preg_replace('/\D+/', '', $contact);

        /*
         | An address is matched as written; a number by its last nine
         | digits, so «+963 912 345 678» finds the ticket that was opened
         | with «0912345678». A leading zero and a country key are the two
         | ways the same number is written in this country, and a visitor
         | following their own ticket should not have to remember which one
         | they typed a week ago. Nine digits plus an exact reference is a
         | narrow enough pair to be a lookup rather than a guess.
         */
        $normalised = mb_strlen($digits) >= 9
            ? mb_substr($digits, -9)
            : ($digits !== '' ? $digits : mb_strtolower($contact));

        return hash_hmac('sha256', $normalised, (string) config('app.key'));
    }

    /**
     * T-257 — a confidential report is not on the general desk.
     *
     * «يجب أن يفرض الخادم فصلًا في الصلاحيات يمنع الدعم العام من قراءة
     * محتوى البلاغ أو مرفقاته» — their own words, and the reason this is a
     * query and not a hidden column on a screen.
     *
     * Keyed on the reading permission and not the handling one, because
     * they are two different acts: the oversight committee reads these
     * reports — that is why the path exists — and writes nothing, since
     * `is_read_only` refuses every write whatever the matrix says. Acting
     * on a report is the executive's.
     */
    public function scopeReadableBy(Builder $query, ?User $user): Builder
    {
        if ($user && $user->can_('read_confidential_complaint')) {
            return $query;
        }

        return $query->where('is_confidential', false);
    }

    /**
     * T-416 — the complaints that are not about this person.
     *
     * «لا يحقق الشخص في شكوى عليه», the phase-two acceptance line for
     * complaints. The model already refused to assign a ticket to its own
     * subject (rule 14), but the subject could still open it: every holder of
     * `handle_complaint` saw every row, so the person complained about read
     * the reporter's words and could change the ticket's status and answer.
     * A wall that keeps someone from owning a ticket but lets them edit it is
     * not a wall.
     */
    public function scopeNotAbout(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereNull('against_user_id')
            ->orWhere('against_user_id', '<>', $user->getKey()));
    }

    /** T-416 — whether this ticket is about that person. */
    public function isAbout(?User $user): bool
    {
        return $user !== null
            && $this->against_user_id !== null
            && (int) $this->against_user_id === (int) $user->getKey();
    }

    /*
     | T-319 — an appeal is for a ticket that was answered, and it is heard
     | once. A second «you still did not do me justice» on the same reference
     | is not an appeal, it is the same appeal again.
     */
    public function mayBeAppealed(): bool
    {
        return $this->appealed_at === null
            && in_array($this->status, self::DECIDED_STATUSES, true);
    }

    /*
     | T-429 — a ticket settled with nobody named as its owner («new →
     | resolved» needs none) left appealed_from_owner_id empty, so the desk
     | that decided it could take the appeal and decide it again. The desk is
     | the one whose save moved the ticket from an open status into a
     | decision, as the append-only log recorded it: «resolved → closed» by
     | somebody else is a filing, not the decision, and does not replace it.
     |
     | Once appealed, it is the decision that was appealed against: only the
     | rows written before the appeal's own row are read.
     */
    public function decidedBy(): ?int
    {
        $rows = $this->auditEntries()->whereIn('action', ['created', 'updated']);

        if ($this->appealed_at !== null) {
            $appealRow = $this->auditEntries()->whereNotNull('after_json->appealed_at')->min('id');

            if ($appealRow !== null) {
                $rows->where('id', '<', $appealRow);
            }
        }

        $actor = $rows
            ->whereIn('after_json->status', self::DECIDED_STATUSES)
            ->where(fn ($q) => $q
                ->whereNull('before_json->status')
                ->orWhereNotIn('before_json->status', self::DECIDED_STATUSES))
            ->whereNotNull('actor_id')
            ->orderByDesc('id')
            ->value('actor_id');

        return $actor === null ? null : (int) $actor;
    }

    protected static function booted(): void
    {
        static::saving(function (self $m) {
            /** Rule 14 — a complaint is never assigned to the person it is about. */
            // T-422 — compared as numbers: a form posts the id as a string,
            // and «5» against 5 under === let the subject become the owner.
            // Asked when either side is being set, so the morning sweep's own
            // stamp on an old row that broke the rule does not stop the sweep.
            if (($m->isDirty('owner_id') || $m->isDirty('against_user_id'))
                && $m->owner_id && $m->against_user_id && (int) $m->owner_id === (int) $m->against_user_id) {
                throw new \RuntimeException(__('sanabel.complaints.owner_conflict'));
            }

            /*
             | T-319 — «محقّق مستقلّ». An appeal says the first answer was
             | wrong, so handing the ticket back to the desk that gave that
             | answer is not a review of it. The refusal is here rather than on
             | the screen because the screen is not the only way a ticket is
             | assigned.
             */
            if ($m->owner_id && $m->appealed_from_owner_id
                && (int) $m->owner_id === (int) $m->appealed_from_owner_id) {
                throw new \RuntimeException(__('sanabel.complaints.appeal_same_owner'));
            }

            /*
             | T-427 — a status changes only along TRANSITIONS, by any path.
             |
             | The one way back from a decision is the appeal, recognised by
             | its own stamp being set in this very save on a ticket that had
             | none: no flag to pass, and nothing a screen can forge without
             | also spending the reporter's only appeal.
             */
            if ($m->exists && $m->isDirty('status')) {
                $from = (string) $m->getOriginal('status');
                $to = (string) $m->status;

                $isAppeal = in_array($from, self::DECIDED_STATUSES, true)
                    && $to === 'new'
                    && $m->getOriginal('appealed_at') === null
                    && $m->isDirty('appealed_at') && $m->appealed_at !== null;

                if (! $isAppeal && ! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                    throw new \RuntimeException(__('sanabel.complaints.transition_refused', [
                        'from' => __('sanabel.complaint_status.'.$from),
                        'to' => __('sanabel.complaint_status.'.$to),
                    ]));
                }
            }

            /*
             | T-427 — the conditions. Keyed on the status being set, so the
             | morning's stamp and the erasure's sweep on an old row pass by.
             */
            if ($m->isDirty('status') && in_array($m->status, self::HELD_STATUSES, true) && ! $m->owner_id) {
                throw new \RuntimeException(__('sanabel.complaints.needs_owner', [
                    'status' => __('sanabel.complaint_status.'.$m->status),
                ]));
            }

            /*
             | T-429 — an appeal clears the owner and remembers whose answer
             | it was, but «new → resolved» needs no owner, so the desk whose
             | answer was appealed could settle it again without naming
             | anybody and the independent-investigator check never ran. An
             | appealed ticket is decided only by a named owner, and that
             | owner is then held against appealed_from_owner_id above.
             */
            if ($m->isDirty('status') && in_array($m->status, self::DECIDED_STATUSES, true)
                && $m->appealed_at !== null && ! $m->owner_id) {
                throw new \RuntimeException(__('sanabel.complaints.needs_owner', [
                    'status' => __('sanabel.complaint_status.'.$m->status),
                ]));
            }

            /*
             | T-429 — and the owner is not the only hand on it. The desk whose
             | answer was appealed could name a colleague as owner and press
             | «resolved» itself; the decision is then still its own. Asked of
             | whoever saves, so a save with nobody signed in (the morning's
             | sweep) is not refused.
             |
             | T-429, third round — and the hand that decided may not be the
             | owner of the time: a ticket owned by Y and resolved by X was
             | appealed «from» Y, and X could then name himself and decide it
             | again. Both are held off: the owner it was appealed from, and
             | whoever saved the decision that was appealed.
             */
            if ($m->isDirty('status') && in_array($m->status, self::DECIDED_STATUSES, true)
                && $m->appealed_at !== null) {
                $barred = array_values(array_filter([(int) $m->appealed_from_owner_id, (int) $m->decidedBy()]));

                if ($m->owner_id && in_array((int) $m->owner_id, $barred, true)) {
                    throw new \RuntimeException(__('sanabel.complaints.appeal_same_owner'));
                }

                if (auth()->id() !== null && in_array((int) auth()->id(), $barred, true)) {
                    throw new \RuntimeException(__('sanabel.complaints.appeal_same_decider'));
                }
            }

            if ($m->isDirty('status') && in_array($m->status, self::DECIDED_STATUSES, true) && blank($m->resolution_ar)) {
                throw new \RuntimeException(__('sanabel.complaints.decision_text_required'));
            }

            // T-257 — choosing the confidential kind is choosing the wall.
            if ($m->category === self::CONFIDENTIAL_CATEGORY) {
                $m->is_confidential = true;
            }
        });
    }
}
