<?php

namespace App\Models;

use App\Filament\Pages\ManageSettings;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * T-305 — a bar lifted for one named person on one named file, by somebody
 * else, for a reason written down.
 *
 * «عدم إتاحة تجاوز المنع إلا بصلاحية مستقلة, وسبب موثق, ومراجعة رقابية.»
 * The first is a key of its own, the second is required here, and the third
 * is the audit log, which the oversight committee reads.
 */
class ConflictWaiver extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'expires_on' => 'date',
            // T-423
            'reviewed_at' => 'datetime',
            'review_alerted_at' => 'datetime',
            // T-466
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        /*
         | T-466 — «موافقون على مدة 30 يوماً كحد أقصى للاستثناء», the
         | association, 15 December.
         |
         | Here rather than on the form or in the service alone, because
         | neither is the only way a row is written. Only a term being
         | written is held to it: ending a waiver early or reviewing it
         | touches neither column, and a row granted before this rule, or
         | under a longer setting, keeps the term it was given.
         |
         | An empty term is left to ConflictOfInterest::waive, which refuses
         | it on every new grant (T-420); rows written before T-420 hold one.
         */
        static::saving(function (self $waiver) {
            if ($waiver->exists && ! $waiver->isDirty(['expires_on', 'granted_at'])) {
                return;
            }

            /*
             | T-468 — a term written empty, on a new row or over one in force,
             | lifts the bar for ever. Rows written empty before T-420 keep
             | theirs: only a write that touches the term reaches this line.
             */
            if ($waiver->expires_on === null) {
                throw new RuntimeException(__('sanabel.conflict.waiver_expiry_required'));
            }

            // T-468 — counted from today at the latest: a grant dated ahead
            // would otherwise stretch the term from a day not yet come.
            $from = $waiver->granted_at !== null && $waiver->granted_at->lt(now())
                ? $waiver->granted_at
                : now();

            $last = self::lastDayFor($from);

            if ($waiver->expires_on->gt($last)) {
                throw new RuntimeException(__('sanabel.conflict.waiver_too_long', [
                    'days' => self::maxDays(),
                    'date' => $last->toDateString(),
                ]));
            }
        });
    }

    /**
     * T-466 — the longest term a waiver may be granted for, in days. The
     * association's thirty is the ceiling the settings screen allows; it may
     * be set shorter, never longer.
     */
    public static function maxDays(): int
    {
        [$fewest, $most] = ManageSettings::RANGES['conflict_waiver_max_days'];

        return max($fewest, min($most, (int) Setting::value(
            'conflict_waiver_max_days',
            config('sanabel.setting_defaults.conflict_waiver_max_days'),
        )));
    }

    /**
     * The last day a waiver granted on this day may run to. The day it is
     * granted is the first of its days, and the last day is inside the term
     * (hasRunOut), so thirty days granted on the 1st run to the 30th.
     */
    public static function lastDayFor(Carbon $grantedAt): Carbon
    {
        return $grantedAt->copy()->startOfDay()->addDays(self::maxDays() - 1);
    }

    /*
     | T-318 — «الاستثناء المؤقّت».
     |
     | An empty end date is a waiver with no end, which is every waiver
     | granted before today: giving those one now would change a decision
     | somebody made under different terms.
     |
     | The last day is inside the term, as it is for a provider's agreement
     | (T-314): a date cast holds midnight on that day, so comparing it to
     | `now()` would end the waiver on the morning of the day it runs until.
     */
    public function hasRunOut(): bool
    {
        return $this->expires_on !== null
            && $this->expires_on->lt(now()->startOfDay());
    }

    /*
     | T-466 — «وإنهاء الاستثناء عند انتهاء المهمة»: ended by a hand before its
     | term, because the task it was granted for is done.
     */
    public function wasEndedEarly(): bool
    {
        return $this->revoked_at !== null;
    }

    /** No longer lifting anything: ended early, or past its term. */
    public function hasEnded(): bool
    {
        return $this->wasEndedEarly() || $this->hasRunOut();
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
