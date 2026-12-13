<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-322 — one line of the statement, and the verdict the matching reached.
 *
 * Written once as a reading of the file. T-435 adds the one change a line may
 * undergo afterwards: a `no_match` line proposed by one hand and approved by
 * another as a general donation from the unknown donor. Each of those two
 * steps writes its own named audit row; the Auditable trait is not used, as
 * it would write a row for every line of every upload.
 */
class DonationImportRow extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    /** A row that will verify a donation when the import is approved. */
    public const READY = 'ready';

    /** T-435 — a line no donation answers to. */
    public const NO_MATCH = 'no_match';

    /** T-435 — proposed as a general donation, waiting for a second hand. */
    public const UNKNOWN_PROPOSED = 'unknown_proposed';

    /** T-435 — recorded as a general donation from the unknown donor. */
    public const RECORDED_UNKNOWN = 'recorded_unknown';

    protected function casts(): array
    {
        return [
            'received_on' => 'date',
            'amount' => 'integer',
            'row_no' => 'integer',
            'unknown_proposed_at' => 'datetime',
            'unknown_approved_at' => 'datetime',
        ];
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(DonationImport::class, 'donation_import_id');
    }

    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }

    public function unknownProposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unknown_proposed_by');
    }

    public function unknownApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unknown_approved_by');
    }
}
