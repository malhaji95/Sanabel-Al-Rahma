<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * T-363 — سفير سنابل الوفاء: الحساب, والميثاق, والرابط.
 *
 * The first of the two stages our reading of V4.1 proposed and the
 * association approved — the one that waits on nothing. An ambassador here is
 * a relationship and not a score: the points, the sunbula and the levels are
 * the second stage, and they wait on values the association still owes.
 *
 * Three rules hold it up, and all three are here rather than on a screen,
 * because a screen is one way in and a seeder, a console command and a test
 * are three more.
 */
class Ambassador extends Model
{
    use Auditable;
    use SoftDeletes;
    use TracksCreator;

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const CLOSED = 'closed';

    public const STATUSES = [self::PENDING, self::ACTIVE, self::SUSPENDED, self::CLOSED];

    /*
     | T-372 — «السبب الذي كُتِب ورُمِي».
     |
     | The panel's own suspend action asks for a reason, requires it, and
     | refuses fewer than five letters. It then wrote it with update(), and
     | every field but `status` fell out of the mass assignment unheard: the
     | screen said «تم الإيقاف», the reason was never stored, and nobody could
     | afterwards say why an ambassador had been stopped. The same silence
     | swallowed who activated, suspended or closed an account, and when.
     |
     | `code` stays out, deliberately and by T-363's rule: the link is printed
     | on a card and handed to people, so it is permanent and no form may
     | rewrite it.
     */
    protected $fillable = [
        'user_id', 'status', 'charter_version', 'charter_accepted_at', 'privacy_accepted_at',
        'activated_at', 'activated_by',
        'suspended_at', 'suspended_by', 'suspend_reason_ar',
        'closed_at', 'closed_by',
        // T-485 / T-486 / T-488 — stage two: activity, the hold, what was told.
        'first_link_opened_at', 'last_link_opened_at',
        'points_held_at', 'points_held_by', 'points_hold_reason_ar',
        'sunbulas_notified', 'level_notified', 'first_donation_notified_at',
        'recognition_consent_at',
    ];

    protected function casts(): array
    {
        return [
            'charter_accepted_at' => 'datetime',
            'privacy_accepted_at' => 'datetime',
            'activated_at' => 'datetime',
            'suspended_at' => 'datetime',
            'closed_at' => 'datetime',
            'first_link_opened_at' => 'datetime',
            'last_link_opened_at' => 'datetime',
            'points_held_at' => 'datetime',
            'first_donation_notified_at' => 'datetime',
            'recognition_consent_at' => 'datetime',
            'sunbulas_notified' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Every donation that came in through this ambassador's link (T-345). */
    public function assignments()
    {
        return $this->morphMany(DonationAssignment::class, 'subject')
            ->where('kind', DonationAssignment::AMBASSADOR);
    }

    /** T-485 — the points ledger, append-only. */
    public function points()
    {
        return $this->hasMany(AmbassadorPoint::class);
    }

    /** T-485 — under a suspicion hold (T-488): nothing of theirs settles. */
    public function pointsHeld(): bool
    {
        return $this->points_held_at !== null;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /** Whether the two acceptances this account cannot be active without are in. */
    public function hasAccepted(): bool
    {
        return $this->charter_accepted_at !== null && $this->privacy_accepted_at !== null;
    }

    protected static function booted(): void
    {
        static::creating(function (self $ambassador) {
            /*
             | The link, minted once. Ten characters from the same alphabet
             | the referral cards use, upper case because it is read aloud
             | down a telephone as often as it is clicked.
             */
            $ambassador->code ??= self::mintCode();

            /*
             | And the status it starts in. The column has a default, but a
             | default is applied by the database after this guard has already
             | read the row — so the model says it, and the guard below sees a
             | status rather than a null.
             */
            $ambassador->status ??= self::PENDING;
        });

        static::updating(function (self $ambassador) {
            /*
             | «الرابط الشخصي الثابت» — a link printed on a card and sent to
             | fifty people does not get to change. The column is written once
             | and refused afterwards, whatever screen asks.
             */
            if ($ambassador->isDirty('code')) {
                throw new \RuntimeException(__('sanabel.ambassador.code_is_permanent'));
            }
        });

        $guard = function (self $ambassador) {
            if (! in_array($ambassador->status, self::STATUSES, true)) {
                throw new \RuntimeException(__('sanabel.ambassador.unknown_status'));
            }

            /*
             | An ambassador speaks for the association to people who have
             | never met it. A charter nobody accepted is a charter nobody is
             | held to, so the account cannot be active without both
             | acceptances — on the way in as well as on the way through,
             | because a row created active would otherwise walk past this.
             */
            if ($ambassador->status === self::ACTIVE && ! $ambassador->hasAccepted()) {
                throw new \RuntimeException(__('sanabel.ambassador.needs_the_charter'));
            }
        };

        static::creating($guard);
        static::updating($guard);
    }

    /** A code nobody else holds. */
    public static function mintCode(): string
    {
        do {
            $code = Str::upper(Str::random(10));
        } while (static::withTrashed()->where('code', $code)->exists());

        return $code;
    }
}
