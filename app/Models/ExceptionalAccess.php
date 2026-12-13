<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-423 — every exceptional access in one list: a break-glass grant (T-356)
 * and a conflict-of-interest waiver (T-305/T-318), read from the view
 * `exceptional_accesses`.
 *
 * Read-only, as the audit log is. A review is written to the row it reads,
 * through ExceptionReview, never through this model.
 *
 * Whether a row is open is decided here against the application's clock, not
 * in the view, so «ينتهي تلقائيًا» means the same thing on this screen as it
 * does in PermissionService and ConflictOfInterest.
 */
class ExceptionalAccess extends Model
{
    public const KINDS = [
        'break_glass' => BreakGlassGrant::class,
        'conflict_waiver' => ConflictWaiver::class,
    ];

    protected $table = 'exceptional_accesses';

    protected $primaryKey = 'ref';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'ended_at' => 'datetime',
            'revoked_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'review_alerted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn () => throw new \RuntimeException('exceptional_accesses is a view'));
        static::deleting(fn () => throw new \RuntimeException('exceptional_accesses is a view'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    /** Closed early, or past its end. A waiver with no end never ends. */
    public function hasEnded(): bool
    {
        return $this->ended_at !== null && $this->ended_at->lessThanOrEqualTo(now());
    }

    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->starts_at?->isFuture() => 'waiting',
            $this->hasEnded() => 'expired',
            default => 'open',
        };
    }

    /** Ended, and nobody has read it again yet. */
    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->whereNull('reviewed_at')->where('ended_at', '<=', now());
    }

    /** The row this one reads: the grant or the waiver itself. */
    public function sourceQuery(): Builder
    {
        return (self::KINDS[$this->kind])::query()->whereKey($this->source_id);
    }
}
