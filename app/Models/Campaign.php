<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use App\Services\AmbassadorPoints;
use App\Services\CoverageService;
use App\Services\ProgressBand;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Campaign extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $fillable = [
        'reference_no',
        'beneficiary_id', 'title_ar', 'body_ar', 'image', 'goal_amount',
        'starts_on', 'ends_on',
        'currency', 'wallet_encrypted', 'surplus_policy_text_ar', 'is_published', 'status',
        'fund_id', 'created_by',
        // T-494 — null, or the path the campaign belongs to (PATHS).
        'path',
    ];

    /** T-494 — the paths a campaign may belong to; the database holds the same list. */
    public const PATHS = ['volunteer'];

    protected $hidden = ['wallet_encrypted'];

    protected function casts(): array
    {
        return [
            'wallet_encrypted' => 'encrypted',
            'is_published' => 'boolean',
            'goal_amount' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function basketItems(): HasMany
    {
        return $this->hasMany(BasketItem::class);
    }

    /**
     * Raised and held are derived from the allocations and the live baskets,
     * never stored. A campaign that carried its own totals could disagree with
     * the money underneath it, and only one of the two could be right.
     */
    public function collectedAmount(): int
    {
        return app(CoverageService::class)->campaignConfirmed($this);
    }

    public function reservedAmount(): int
    {
        return app(CoverageService::class)->campaignReserved($this);
    }

    public function progressPercent(?int $collected = null): int
    {
        return $this->goal_amount > 0
            ? (int) min(100, floor(100 * ($collected ?? $this->collectedAmount()) / $this->goal_amount))
            : 0;
    }

    /**
     * T-123 — the picture the association uploaded, or null.
     *
     * The same rule as a home page card: a path under `images/` ships with
     * the application and anything else was uploaded to the public disk.
     */
    public function imageUrl(): ?string
    {
        if (! $this->image) {
            return null;
        }

        return str_starts_with($this->image, 'images/')
            ? asset($this->image)
            : Storage::disk('public')->url($this->image);
    }

    /**
     * T-123 — how far along the bar is, as the association reads it.
     *
     * «تحت 40 بالمية اللون الاحمر، ومن 41 الى 80 باللون البرتقالي، ومن 81 الى
     * 99 اخضر فاتح، اما المكتملة تكون باللون الاخضر الغامق», 26 October. The
     * colour is a word here and a class in the stylesheet, so the bands are
     * named in one place rather than written into a template.
     */
    public function progressBand(?int $percent = null): string
    {
        $percent ??= $this->progressPercent();

        // T-138 — the same four bands the family cards draw, named once.
        return ProgressBand::of($percent);
    }

    /*
     | T-263 — «الأبواب»: «نقدر نغير بالأبواب من عندنا أو إصدار أبواب جديدة,
     | والمبالغ تروح على رقم ملف الباب, تكون مقيدة له», 5 November.
     |
     | A door is a standing collection: «كفالة حلقة قرآن» has no target to
     | reach and no family of its own, and it goes on taking money for as
     | long as the association keeps it open. Two properties say that, and
     | they are kept apart because each is true on its own:
     |
     |   · no goal  — nothing bounds what may be pledged to it, and reaching
     |                a figure never closes it.
     |   · no family — the money it holds names nobody until the association
     |                places it, which is `GeneralMoneyService`'s half.
     |
     | Both were refused before this. `acceptsPledges()` read `raised < goal`,
     | so a campaign with no goal answered «0 < 0» and turned away every
     | pledge; and `closeFundingIfMet()` read `raised >= goal`, so the first
     | pound to arrive marked it funded and shut it. A door could neither be
     | given to nor stay open.
     */
    public function isOpenEnded(): bool
    {
        return (int) $this->goal_amount <= 0;
    }

    /** A door: a campaign that stands for a kind of need rather than a family. */
    public function isDoor(): bool
    {
        return $this->beneficiary_id === null;
    }

    public function acceptsPledges(?int $collected = null): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        return $this->isOpenEnded()
            || (($collected ?? $this->collectedAmount()) + $this->reservedAmount()) < $this->goal_amount;
    }

    /**
     * Reaching the goal closes funding; it never completes the campaign. The
     * money still has to be moved and its delivery proved, which is what
     * `awaiting_execution` and then `completed` stand for.
     */
    /**
     * Inside its window. A campaign with no dates is always open, which is how
     * every campaign behaved before the dates existed.
     */
    public function isOpenToday(): bool
    {
        $today = now()->startOfDay();

        return ! ($this->starts_on && $today->lt($this->starts_on))
            && ! ($this->ends_on && $today->gt($this->ends_on));
    }

    /**
     * Past its end without reaching the goal. The money raised stays where it
     * is; what happens to it is decided by the campaign's own policy, which the
     * donor read before paying.
     */
    public function lapseIfOverdue(?int $collected = null): void
    {
        if ($this->status !== 'active' || ! $this->ends_on) {
            return;
        }

        if (now()->startOfDay()->lte($this->ends_on)) {
            return;
        }

        if (($collected ?? $this->collectedAmount()) < $this->goal_amount) {
            $this->forceFill(['status' => 'lapsed'])->save();
        }
    }

    public function closeFundingIfMet(?int $collected = null): void
    {
        // T-263 — a door has no figure to reach, so nothing closes it but
        // the association saying so on its own screen.
        if ($this->isOpenEnded()) {
            return;
        }

        $raised = $collected ?? $this->collectedAmount();

        if ($this->status === 'active' && $raised >= $this->goal_amount) {
            $this->forceFill(['status' => 'funded'])->save();

            // T-486 — the ambassadors who shared it are told it is funded.
            app(AmbassadorPoints::class)->noticeFunded($this);

            return;
        }

        // A reversal can take a funded campaign back below its goal.
        if ($this->status === 'funded' && $raised < $this->goal_amount) {
            $this->forceFill(['status' => 'active'])->save();
        }
    }

    /**
     * T-263 — the number the association quotes for a door, in the scheme
     * they chose for a family on 29 October. `SWA-0001` is a family and
     * `SWB-0001` is a door, one letter apart.
     *
     * Four digits because that is what T-191 wrote; `str_pad` only pads, so
     * the ten thousandth is `SWB-10000` rather than a collision.
     */
    public static function nextReferenceNo(): string
    {
        $next = (int) static::withTrashed()->max('id') + 1;

        return 'SWB-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /** surplus_policy_text_ar is mandatory before publishing (rule 7). */
    protected static function booted(): void
    {
        static::creating(function (self $campaign) {
            $campaign->reference_no ??= self::nextReferenceNo();
        });

        static::saving(function (self $m) {
            if ($m->is_published && blank($m->surplus_policy_text_ar)) {
                throw new \RuntimeException(__('sanabel.campaigns.surplus_policy_required'));
            }

            // T-434 — the day a donor's window to ask for their money opens.
            if ($m->isDirty('status')) {
                $m->cancelled_at = $m->status === 'cancelled' ? now() : null;
            }
        });
    }
}
