<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-434 — money given back to a donor who asked for it.
 *
 * Only the part of a donation nobody has spent, only for a wrong amount or a
 * cancellation, never for a campaign's surplus, and with the transfer's fee
 * taken from what is returned. Prepared, reviewed and executed by three
 * different people; what leaves the fund is a reversal row (rule 5).
 */
class DonationRefund extends Model
{
    use Auditable, SoftDeletes, TracksCreator;

    public const REASONS = ['wrong_amount', 'donation_cancelled', 'campaign_cancelled'];

    public const STATUSES = ['prepared', 'approved', 'rejected', 'executed'];

    /** The statuses that hold a donation: one at a time (the partial unique index). */
    public const LIVE = ['prepared', 'approved', 'executed'];

    protected $fillable = [
        'donation_id', 'reason', 'note_ar', 'requested_on', 'channel', 'wallet_encrypted',
        'gross_amount', 'fee_amount', 'net_amount', 'currency', 'status',
        'prepared_by', 'prepared_at', 'created_by',
    ];

    protected $hidden = ['wallet_encrypted'];

    protected function casts(): array
    {
        return [
            'wallet_encrypted' => 'encrypted',
            'gross_amount' => 'integer',
            'fee_amount' => 'integer',
            'net_amount' => 'integer',
            'requested_on' => 'date',
            'prepared_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'executed_at' => 'datetime',
        ];
    }

    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }

    public function reversal(): BelongsTo
    {
        return $this->belongsTo(Donation::class, 'reversal_donation_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    public function proof(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'proof_media_id');
    }
}
