<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-488 — a correction of an ambassador's points or attribution, by three
 * hands (V4.1 §13): «مسؤول المسار يطلب التصحيح، مراجع مستقل يتحقق، معتمد
 * ثالث يقرر؛ النظام يسجل الفرق فقط».
 *
 * Three different people, refused here and again by the database's CHECK.
 * What an approved correction changes is never the ledger: it is a tag moved
 * under this row's number, and the difference the engine then writes.
 */
class AmbassadorPointCorrection extends Model
{
    use Auditable;
    use SoftDeletes;

    public const ATTRIBUTION = 'attribution';

    public const POINTS = 'points';

    public const KINDS = [self::ATTRIBUTION, self::POINTS];

    public const STATUSES = ['requested', 'verified', 'approved', 'rejected'];

    protected $fillable = [
        'ambassador_id', 'donor_id', 'donation_id', 'kind', 'payload_json', 'reason_ar', 'status',
        'requested_by', 'verified_by', 'decided_by', 'verified_at', 'decided_at', 'decision_note_ar', 'applied_at',
    ];

    protected $casts = [
        'payload_json' => 'array',
        'verified_at' => 'datetime',
        'decided_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    public function ambassador(): BelongsTo
    {
        return $this->belongsTo(Ambassador::class);
    }

    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    protected static function booted(): void
    {
        static::saving(function (self $correction) {
            if (! in_array($correction->kind, self::KINDS, true) || ! in_array($correction->status, self::STATUSES, true)) {
                throw new \RuntimeException(__('sanabel.ambassador_corrections.unknown'));
            }

            $hands = array_values(array_filter([
                $correction->requested_by, $correction->verified_by, $correction->decided_by,
            ], fn ($id) => $id !== null));

            if (count($hands) !== count(array_unique(array_map('intval', $hands)))) {
                throw new \RuntimeException(__('sanabel.ambassador_corrections.three_hands'));
            }
        });

        static::deleting(fn () => throw new \RuntimeException(__('sanabel.ambassador_corrections.never_deleted')));
    }
}
