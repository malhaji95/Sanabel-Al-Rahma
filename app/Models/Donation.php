<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Donation extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    /** Fields a reversal row is allowed to touch on an already-verified donation. */
    /**
     * Rule 5 guards the money, not the paperwork filed against it. Reversing
     * the status is one permitted change; attaching the record of the transfer
     * the association made onward is the other, because it adds evidence and
     * moves no figure. Everything else on a verified donation is frozen.
     */
    private const REVERSAL_SAFE_FIELDS = ['status', 'updated_at'];

    private const EVIDENCE_FIELDS = ['transfer_record_media_id', 'updated_at'];

    protected $fillable = [
        'reference_no', 'receipt_token',
        'donor_id', 'route', 'designation', 'amount', 'currency', 'transaction_ref', 'receipt_media_id',
        'status', 'verified_by', 'verified_at', 'reject_reason', 'fund_id', 'basket_id',
        // T-367 — the campaign a visitor opened and gave to.
        'campaign_id',
        // T-370 — and the file, for the same reason and by the same route.
        'beneficiary_id',
        'transfer_record_media_id',
        'reversal_of_id', 'created_by',
        // T-498 — the two extras a donor may add, beside the donation and never in it.
        'fee_cover_amount', 'sustain_amount',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
        'amount' => 'integer',
        'fee_cover_amount' => 'integer',
        'sustain_amount' => 'integer',
    ];

    /**
     * T-498 — what the donor actually paid: the donation, the fees they chose
     * to cover and their «سهم في استدامة الخير».
     *
     * `amount` stays the donation alone, the one figure coverage, campaigns,
     * points and the impact report read. This is the figure the money that
     * arrived is held against: the bill opened at شام كاش, the statement
     * line matched by the accountant, the receipt's «الإجمالي».
     */
    public function totalPaid(): int
    {
        return (int) $this->amount + (int) $this->fee_cover_amount + (int) $this->sustain_amount;
    }

    /**
     * T-498 — the most one donation may be (config `donation_amount_max`),
     * held as a `max:` rule on every form an amount is typed on, so that the
     * donation and its two extras added up stay an integer.
     */
    public static function maxAmount(): int
    {
        return max(1, (int) config('sanabel.donation_amount_max', 1_000_000_000_000));
    }

    /**
     * T-498 — the database's own bound on each extra (10^15, the CHECK on
     * `fee_cover_amount` and `sustain_amount`). A fee cover or a total paid
     * worked out above it is refused on the form, never sent to the database.
     */
    public const EXTRA_MAX = 1_000_000_000_000_000;

    /**
     * T-203 — «ضروري كل تبرع ياخذ رقم تذكرة أو طلب», 1 November.
     *
     * Issued here rather than by whoever writes the row, so that no path into
     * the table can leave one without a number: the basket, the general gift,
     * the guest gift, a reversal, a seeder and a test all pass through this.
     *
     * `transaction_ref` is the bank's number and stays the bank's. This is
     * the platform's, and it is the one to quote in a message or on the
     * telephone: the association can read it back before the donor has sent
     * anything, and a donor who mistyped the bank's reference still has one.
     *
     * The year and a running count inside it, as a payment order (DO-26-…)
     * and a complaint (CMP-26-…) already are. Soft-deleted rows are counted,
     * so a number is never handed out twice.
     */
    public static function nextReference(): string
    {
        $year = now()->format('y');
        $count = self::withTrashed()->whereYear('created_at', now()->year)->count() + 1;

        return sprintf('DN-%s-%05d', $year, $count);
    }

    /**
     * The record of the transfer the association made onward, uploaded by
     * finance and shown to the donor. Not the donor's own deposit slip.
     */
    public function transferRecord(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'transfer_record_media_id');
    }

    /**
     * T-181 — the donor's own deposit slip, the one they uploaded themselves.
     *
     * The other way round from `transferRecord()` above, and the two are
     * easily confused: this is the paper the donor hands in, that is the paper
     * the association hands back. A donor whose receipt was refused is shown
     * their own, beside the reason, so they can see what was read.
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'receipt_media_id');
    }

    /**
     | T-345 — the labels this donation carries: who brought it, whose file it
     | belongs to. They hold no money; `allocations()` is where the money is,
     | and it is recorded exactly once.
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(DonationAssignment::class);
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    public function basket(): BelongsTo
    {
        return $this->belongsTo(Basket::class);
    }

    /** T-241 — the cards given on this transfer, where it is a gift. */
    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class);
    }

    /** T-367 — the campaign this money was given to, when a visitor named one. */
    public function campaign()
    {
        return $this->belongsTo(Campaign::class);
    }

    /** T-370 — the file this money was given for, when a visitor named one. */
    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(DonationAllocation::class);
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversal()
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    /** T-434 — the refunds asked for against this donation, live or not. */
    public function refunds(): HasMany
    {
        return $this->hasMany(DonationRefund::class);
    }

    /** T-434 — the one refund that holds this donation, if any. */
    public function liveRefund()
    {
        return $this->hasOne(DonationRefund::class)->whereIn('status', DonationRefund::LIVE);
    }

    /**
     * T-449 — what a verified original still holds once the money given back
     * from it is taken off: its amount less its reversal rows.
     *
     * A full reversal marks the original `reversed`, so a «verified and not a
     * reversal» sum drops it. A partial refund (T-434) leaves the original
     * `verified` at its full amount, and its reversal row is a reversal, so
     * the same sum went on counting the refunded part. Every money total
     * that reads «verified and not a reversal» sums this instead of
     * `amount`, and counts the refund in the period of the original.
     */
    public static function heldAmount(): Expression
    {
        return DB::raw('donations.amount - COALESCE((SELECT SUM(r.amount) FROM donations r'
            .' WHERE r.reversal_of_id = donations.id AND r.deleted_at IS NULL), 0)');
    }

    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }

    /**
     * Rule 5 — a verified donation is never edited. A correction creates a linked
     * reversal row instead. Only the transition to `reversed` is allowed through.
     */
    protected static function booted(): void
    {
        // T-203 — no path into this table may leave a donation unnumbered.
        static::creating(function (self $m) {
            $m->reference_no ??= self::nextReference();

            /*
             | T-262 — and none may leave one without a receipt to show.
             |
             | The number above is what the receipt prints and what the
             | association is asked about on the telephone. This is the
             | address it is read at: unguessable, so that holding one
             | receipt tells you nothing about anybody else's, and needing no
             | account, because a guest donation has none to open it from.
             */
            $m->receipt_token ??= Str::lower(Str::random(32));
        });

        static::updating(function (self $m) {
            // T-498 — a reversed original is frozen as a verified one is: its
            // extras are lines in the operational fund that its reversal row
            // cancels, and zeroing them afterwards would leave that row alone.
            $frozen = in_array($m->getOriginal('status'), ['verified', 'reversed'], true);

            if (! $frozen) {
                return;
            }

            $touched = array_keys($m->getDirty());

            // Attaching evidence changes no amount, so it is allowed on its own.
            if (array_diff($touched, self::EVIDENCE_FIELDS) === []) {
                return;
            }

            $illegal = array_diff($touched, self::REVERSAL_SAFE_FIELDS);
            $reversingOnly = $touched === ['status'] && $m->status === 'reversed';

            if ($illegal || ! $reversingOnly) {
                throw new \RuntimeException(
                    'A verified donation cannot be updated. Create a reversal row instead.'
                );
            }
        });
    }
}
