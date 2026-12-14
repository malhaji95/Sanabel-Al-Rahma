<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Services\PermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-356 — one permission, one person, a number of hours, and a reason.
 *
 * The rules that are not relaxed, held here rather than in the screen that
 * writes a row, because a screen is one way in and a seeder, a console
 * command and a test are three more:
 *
 *   · a grant ends. `expires_at` is required and is held to the ceiling the
 *     association set, so «مفتوح لحين إشعار آخر» is not a state that exists.
 *   · a grant names a key somebody could otherwise hold. A key that is not in
 *     the matrix at all is a typo, and a typo must not become an authority.
 *   · a grant never lifts a hard rule. The oversight committee writes nothing
 *     and the technical account decides nothing, and if either of those could
 *     be set aside for four hours they were never rules.
 */
class BreakGlassGrant extends Model
{
    use Auditable;
    use SoftDeletes;

    /*
     | T-429 — keys the glass never opens. Whoever could open review_exception
     | for somebody could name the reviewer of their own grants, and
     | waive_conflict is the independent key T-305 asked for: neither is
     | independent if it can be handed out for four hours.
     */
    public const UNGRANTABLE_KEYS = ['review_exception', 'waive_conflict'];

    protected $fillable = [
        'user_id', 'permission_key', 'reason_ar', 'granted_by',
        'starts_at', 'expires_at', 'revoked_at', 'revoked_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'review_alerted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        /*
         | Whoever is signed in has already asked about their own grants
         | before reaching this screen, and that answer is now stale. The
         | account the grant is *for* is somebody else, in their own request,
         | which asks afresh.
         */
        $forget = fn () => auth()->user()?->forgetGrants();

        static::saved($forget);
        static::deleted($forget);

        static::saving(function (self $grant) {
            /*
             | T-423 — the rules below are about what was opened. A row that
             | is closed early, or read again after it ended, opens nothing,
             | and holding it to today's ceiling would refuse the review of a
             | grant written under a longer one.
             */
            if ($grant->exists && ! $grant->isDirty(['user_id', 'permission_key', 'reason_ar', 'granted_by', 'starts_at', 'expires_at'])) {
                return;
            }

            if (! in_array($grant->permission_key, PermissionService::permissionKeys(), true)) {
                throw new \RuntimeException(__('sanabel.break_glass.unknown_permission'));
            }

            $grant->starts_at ??= now();

            if ($grant->expires_at === null || $grant->expires_at->lessThanOrEqualTo($grant->starts_at)) {
                throw new \RuntimeException(__('sanabel.break_glass.needs_an_end'));
            }

            $ceiling = (int) Setting::value('break_glass_max_hours', 4);

            if ($grant->starts_at->diffInMinutes($grant->expires_at) > $ceiling * 60) {
                throw new \RuntimeException(__('sanabel.break_glass.too_long', ['hours' => $ceiling]));
            }

            if (trim((string) $grant->reason_ar) === '') {
                throw new \RuntimeException(__('sanabel.break_glass.needs_a_reason'));
            }

            /*
             | T-418 — nobody opens the glass for themselves. The audit of 13
             | December found a grantor could pick their own account: emergency
             | access granted by the person who wanted it is exactly what the
             | two-hand rule in the phase-two text (الفصل بين الإعداد والاعتماد)
             | exists to prevent. Here rather than on the screen, because the
             | screen is not the only way a row is written.
             */
            // T-422 — on creation only: a self-grant opened before this rule
            // must still be closable early, and closing it saves the row.
            if (! $grant->exists && $grant->granted_by !== null && (int) $grant->granted_by === (int) $grant->user_id) {
                throw new \RuntimeException(__('sanabel.break_glass.self_grant'));
            }

            if (! $grant->exists && in_array($grant->permission_key, self::UNGRANTABLE_KEYS, true)) {
                throw new \RuntimeException(__('sanabel.break_glass.ungrantable'));
            }

            /*
             | T-448 — the four roles of item 17 hold their own keys and no
             | other (PermissionService::ROLE_CEILING). `has()` already refuses
             | the rest; refused here as well, so a grant nobody could use is
             | not written down as though it opened something.
             */
            if ((! $grant->exists || $grant->isDirty(['user_id', 'permission_key']))
                && PermissionService::ceilingRefuses(
                    User::withTrashed()->with('role')->find($grant->user_id)?->role?->key,
                    (string) $grant->permission_key,
                )) {
                throw new \RuntimeException(__('sanabel.break_glass.outside_role_ceiling'));
            }
        });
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

    /** Open right now: started, not expired, not revoked. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>', now());
    }

    public function isOpen(): bool
    {
        return $this->revoked_at === null
            && $this->starts_at !== null
            && $this->starts_at->lessThanOrEqualTo(now())
            && $this->expires_at->greaterThan(now());
    }

    /**
     * The roles the association named as able to open one.
     *
     * Empty until they name them, and while it is empty nobody can open a
     * grant at all — the same answer `security_alert_roles` gives, and for
     * the same reason: an authority nobody was named for is not an authority,
     * it is a door with no lock.
     *
     * @return array<int,string>
     */
    public static function authorisedRoles(): array
    {
        return array_values(array_filter((array) Setting::value('break_glass_roles', [])));
    }

    public static function mayGrant(?User $user): bool
    {
        $roles = self::authorisedRoles();

        return $roles !== [] && $user !== null && in_array($user->role?->key, $roles, true);
    }
}
