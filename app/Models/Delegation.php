<?php

namespace App\Models;

use App\Exceptions\DelegationRefused;
use App\Models\Concerns\Auditable;
use App\Services\PermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * T-473 — «صلاحيات نائب رئيس مجلس الأمناء مماثلة لصلاحيات رئيس مجلس الأمناء
 * ضمن تفويض … مع إمكانية منحه صلاحيات إضافية محددة بموجب تفويض من رئيس مجلس
 * الأمناء عند الحاجة، وتوثيق التفويض في السجل الرقابي», 15 December.
 *
 * The chairman, and only the chairman, gives his deputy either all of his own
 * keys or the ones he picks, from a start to a required end, for a written
 * reason. While it is open PermissionService adds those keys to the deputy's
 * own, after every hard rule and ceiling, so it widens what the deputy may do
 * and never what anybody may do. Ended early by the chairman, or by itself at
 * its end. Written, changed and ended in the audit log (Auditable).
 *
 * Held here rather than on the screen, because the screen is one way in.
 */
class Delegation extends Model
{
    use Auditable;
    use SoftDeletes;

    public const GRANTOR_ROLE = 'board_director';

    public const HOLDER_ROLE = 'deputy_board_director';

    /*
     | The keys a delegation does not hand out, by «all» or by name. T-305's
     | independent key: lifting a conflict-of-interest bar does not come with
     | the chairman's other powers. `review_exception`, which the glass never
     | opens (BreakGlassGrant::UNGRANTABLE_KEYS), is delegated: reading the
     | exceptions report and reviewing it is part of what the chairman does,
     | and the review still refuses the hand that held or gave the exception.
     */
    public const UNDELEGABLE_KEYS = ['waive_conflict'];

    /*
     | MariaDB keeps a TIMESTAMP up to 19 January 2038, and a later date is
     | refused by the database as an error rather than as a reason. The last
     | moment a delegation may start or end, held in the model and the picker.
     */
    public const LATEST = '2037-12-31 23:59:59';

    /*
     | A start earlier than now opens nothing that was not already open, and
     | reads in the record as if the deputy held the keys before anybody gave
     | them. A few minutes' grace for the time the form takes to fill.
     */
    public const START_GRACE_MINUTES = 5;

    protected $fillable = [
        'user_id', 'granted_by', 'permission_keys', 'reason_ar',
        'starts_at', 'expires_at', 'revoked_at', 'revoked_by',
    ];

    protected function casts(): array
    {
        return [
            'permission_keys' => 'array',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // As BreakGlassGrant: whoever is signed in asks afresh.
        $forget = fn () => auth()->user()?->forgetGrants();

        static::saved($forget);
        static::deleted($forget);

        static::saving(function (self $delegation) {
            // Ending it early opens nothing, so it is not held to the rules below.
            if ($delegation->exists && ! $delegation->isDirty(['user_id', 'granted_by', 'permission_keys', 'reason_ar', 'starts_at', 'expires_at'])) {
                return;
            }

            $grantor = User::query()->with('role')->find($delegation->granted_by);

            if (! $grantor?->is_active || ! $grantor->hasRole(self::GRANTOR_ROLE)) {
                throw new DelegationRefused(__('sanabel.delegation.only_chairman'));
            }

            $holder = User::query()->with('role')->find($delegation->user_id);

            if (! $holder?->hasRole(self::HOLDER_ROLE)) {
                throw new DelegationRefused(__('sanabel.delegation.only_deputy'));
            }

            $delegation->starts_at ??= now();

            if ((! $delegation->exists || $delegation->isDirty('starts_at'))
                && $delegation->starts_at->lessThan(now()->subMinutes(self::START_GRACE_MINUTES))) {
                throw new DelegationRefused(__('sanabel.delegation.starts_in_the_past'));
            }

            if ($delegation->expires_at === null || $delegation->expires_at->lessThanOrEqualTo($delegation->starts_at)) {
                throw new DelegationRefused(__('sanabel.delegation.needs_an_end'));
            }

            if ($delegation->expires_at->greaterThan(self::latest())) {
                throw new DelegationRefused(__('sanabel.delegation.too_late', ['date' => self::latest()->format('Y-m-d')]));
            }

            if (trim((string) $delegation->reason_ar) === '') {
                throw new DelegationRefused(__('sanabel.delegation.needs_a_reason'));
            }

            $keys = $delegation->permission_keys;

            if ($keys !== null) {
                $keys = array_values(array_unique(array_filter((array) $keys)));

                if ($keys === []) {
                    throw new DelegationRefused(__('sanabel.delegation.needs_keys'));
                }

                $held = array_keys(self::chairmanKeys());

                foreach ($keys as $key) {
                    if (in_array($key, self::UNDELEGABLE_KEYS, true)) {
                        throw new DelegationRefused(__('sanabel.delegation.ungrantable'));
                    }

                    if (app(PermissionService::class)::ceilingRefuses(self::HOLDER_ROLE, $key, delegated: true)) {
                        throw new DelegationRefused(__('sanabel.delegation.beyond_deputy'));
                    }

                    if (! in_array($key, $held, true)) {
                        throw new DelegationRefused(__('sanabel.delegation.beyond_chairman'));
                    }
                }

                $delegation->permission_keys = $keys;
            }
        });
    }

    /**
     * The keys the chairman's role really holds, with their scope: the matrix
     * row after hard rule 1 and the role ceiling (PermissionService::grantedScope),
     * less the keys a delegation does not hand out (UNDELEGABLE_KEYS) and any
     * key the deputy's own role ceiling refuses (PermissionService::ceilingRefuses),
     * which PermissionService::has() would refuse him whatever was given.
     * A delegation gives these and nothing past them, and the screen offers
     * these and no other.
     *
     * @return array<string,string> key => scope
     */
    public static function chairmanKeys(): array
    {
        $role = Role::with('permissions')->where('key', self::GRANTOR_ROLE)->first();

        if (! $role) {
            return [];
        }

        $service = app(PermissionService::class);
        $keys = [];

        foreach ($role->permissions as $permission) {
            $scope = $service->grantedScope($role, $permission);

            if ($scope
                && ! in_array($permission->key, self::UNDELEGABLE_KEYS, true)
                && ! $service::ceilingRefuses(self::HOLDER_ROLE, $permission->key, delegated: true)) {
                $keys[$permission->key] = $scope;
            }
        }

        return $keys;
    }

    /** The last moment a delegation may start or end (LATEST), in the app's zone. */
    public static function latest(): Carbon
    {
        return Carbon::parse(self::LATEST);
    }

    /**
     * What this delegation gives right now: the chairman's keys, narrowed to
     * the ones chosen. Nothing once the chairman who gave it no longer is one.
     *
     * @param  array<string,string>  $chairmanKeys  from chairmanKeys(), passed in to read it once
     * @return array<string,string> key => scope
     */
    public function gives(array $chairmanKeys): array
    {
        if (! $this->givenByAChairman()) {
            return [];
        }

        if ($this->permission_keys === null) {
            return $chairmanKeys;
        }

        return array_intersect_key($chairmanKeys, array_flip($this->permission_keys));
    }

    /**
     * Whether this account acts as the chairman right now: the deputy, under
     * an open delegation of every key (permission_keys NULL) from a chairman
     * who still is one.
     *
     * Asked where the chairman is let in by the name of his office rather
     * than by a key (a legal hold, the administrator's anonymisation door):
     * without a delegation the deputy reads and writes nothing, and a
     * delegation of chosen keys reaches those keys and no door the office
     * opens by its name.
     */
    public static function standsInForTheChairman(User $user): bool
    {
        if (! $user->hasRole(self::HOLDER_ROLE)) {
            return false;
        }

        return self::query()
            ->where('user_id', $user->getKey())
            ->whereNull('permission_keys')
            ->open()
            ->with('grantedBy.role')
            ->get()
            ->contains(fn (self $delegation) => $delegation->permission_keys === null && $delegation->givenByAChairman());
    }

    /** A delegation gives nothing once the chairman who gave it no longer is one. */
    private function givenByAChairman(): bool
    {
        return (bool) $this->grantedBy?->is_active && $this->grantedBy->hasRole(self::GRANTOR_ROLE);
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

    /** Open right now: started, not past its end, not ended early. */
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

    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->starts_at?->isFuture() => 'waiting',
            $this->isOpen() => 'open',
            default => 'expired',
        };
    }
}
