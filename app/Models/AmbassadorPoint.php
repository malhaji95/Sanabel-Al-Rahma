<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-485 — one line of an ambassador's points ledger.
 *
 * «لا تعديل مباشر أو حذف لسجل النقاط» (V4.1 §13). A line is written once and
 * stays: points taken back are a new line with a negative figure, and the
 * only change a line ever takes is the one answer (2) asks for — a pending
 * point settling into an approved one, with the hour it settled.
 *
 * `basis_json` holds what the line was worked out from: the net amount, the
 * donations it was read off, and the rule in force. A recomputation of a past
 * period reads that period's own rule from here («بسعرها وقاعدتها», §14).
 */
class AmbassadorPoint extends Model
{
    public const UPDATED_AT = null;

    public const FINANCIAL = 'financial';

    public const REACH = 'reach';

    public const NEW = 'new';

    /** T-488 — a three-hand correction of points, outside every formula. */
    public const ADJUSTMENT = 'adjustment';

    public const FORMULA_SOURCES = [self::FINANCIAL, self::REACH, self::NEW];

    public const SOURCES = [self::FINANCIAL, self::REACH, self::NEW, self::ADJUSTMENT];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REASONS = ['formula', 'refund', 'reversal', 'correction', 'reconciliation'];

    protected $fillable = [
        'ambassador_id', 'donor_id', 'source', 'period', 'points', 'status',
        'settles_at', 'approved_at', 'reason', 'basis_json', 'correction_id',
    ];

    protected $casts = [
        'points' => 'integer',
        'settles_at' => 'datetime',
        'approved_at' => 'datetime',
        'created_at' => 'datetime',
        'basis_json' => 'array',
    ];

    public function ambassador(): BelongsTo
    {
        return $this->belongsTo(Ambassador::class);
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    protected static function booted(): void
    {
        static::creating(function (self $point) {
            if (! in_array($point->source, self::SOURCES, true) || ! in_array($point->reason, self::REASONS, true)) {
                throw new \RuntimeException(__('sanabel.ambassador_points.ledger_unknown'));
            }

            $point->status ??= self::PENDING;
        });

        static::updating(function (self $point) {
            $dirty = array_keys($point->getDirty());

            $settling = $point->getOriginal('status') === self::PENDING
                && $point->status === self::APPROVED
                && $point->approved_at !== null
                && array_diff($dirty, ['status', 'approved_at']) === [];

            if (! $settling) {
                throw new \RuntimeException(__('sanabel.ambassador_points.ledger_is_append_only'));
            }
        });

        static::deleting(function () {
            throw new \RuntimeException(__('sanabel.ambassador_points.ledger_is_append_only'));
        });
    }
}
