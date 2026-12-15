<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * T-345 — the mark on a donation saying who brought it, or whose file it is.
 *
 * It carries no amount, deliberately: see the migration. A path reads the
 * donation's own figure and works out its own non-financial effect from it —
 * points for an ambassador, a sunbula for a child — and the money itself is
 * recorded once, where it always was.
 *
 * No soft deletes. Rule 3 protects a family, a case and a donation; a label
 * beside a donation is not one of those, and keeping removed labels would make
 * «one ambassador per donation» a rule the database could no longer hold. A
 * removal is still written to the audit log, because the trait is here.
 */
class DonationAssignment extends Model
{
    use Auditable, HasFactory, TracksCreator;

    /** Who brought the donation in. */
    public const AMBASSADOR = 'ambassador';

    /** Whose file it belongs to, in the Baraem path. */
    public const CHILD = 'child';

    /** T-485 — how the donor named the ambassador. */
    public const VIA_LINK = 'link';

    public const VIA_CODE = 'code';

    protected $fillable = ['donation_id', 'kind', 'subject_type', 'subject_id', 'created_by', 'via', 'correction_id'];

    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * T-488 — this very save names an approved attribution correction of this
     * very donation, one that has not moved anything yet. A tag that merely
     * carries a correction's number from an earlier move is not moved by it
     * again, and a correction is used once.
     */
    public function movedByApprovedCorrection(): bool
    {
        return $this->correction_id !== null
            && $this->isDirty('correction_id')
            && AmbassadorPointCorrection::query()
                ->whereKey($this->correction_id)
                ->where('kind', AmbassadorPointCorrection::ATTRIBUTION)
                ->where('status', 'approved')
                ->where('donation_id', $this->donation_id)
                ->whereNull('applied_at')
                ->exists();
    }

    protected static function booted(): void
    {
        /*
         | Rule 5 — verified money is immutable, and what the money earned
         | somebody is part of it. Once the association has confirmed the
         | transfer, the ambassador's points and the child's sunbula have been
         | worked out from a donation that named them; moving the label
         | afterwards would quietly move an award that has already been given.
         |
         | Before verification the label is ordinary data: attach it, correct
         | it, take it off.
         */
        $guard = function (self $assignment): void {
            /*
             | T-488 — «لا يعدل إلا بتصحيح معتمد» (V4.1 §08): the one way a
             | confirmed donation's tag moves is a correction three people
             | approved, for this donation, named on the tag as it moves.
             */
            if ($assignment->donation?->status === 'verified' && ! $assignment->movedByApprovedCorrection()) {
                throw new \RuntimeException(__('sanabel.assignment.frozen'));
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }
}
