<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One payment owed to one family, and every signature it collects. */
class Disbursement extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $guarded = ['id'];

    protected $casts = [
        'period' => 'date',
        'confirmed_at' => 'datetime',
        'approved_at' => 'datetime',
        'executed_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'confirm_due_at' => 'datetime',
        'beneficiary_responded_at' => 'datetime',
        // T-214 — what the data desk did about this line, which is not what
        // happened to the money.
        'followup_closed_at' => 'datetime',
        'returned_to_treasurer_at' => 'datetime',
        'escalated_at' => 'datetime',
        // T-474 — the objection settled, by finance.
        'dispute_settled_at' => 'datetime',
    ];

    public const STATUSES = [
        'confirmed', 'in_order', 'approved', 'rejected', 'executed',
        // What the family themselves said about it.
        'received', 'disputed',
        'failed', 'reconciled',
    ];

    /*
     | T-474 — «تظهر الدفعات التي تم تحويلها فعلياً ضمن التقارير المالية، مع
     | تمييزها بأنها محل اعتراض، ولا تحتسب ضمن المساعدات المؤكد وصولها حتى
     | معالجة الاعتراض وتأكيد الاستلام», 15 December.
     |
     | Money that actually left, whatever the family then said about it. The
     | financial views (the operational reports' money, the fund ledger) read
     | this set, so a disputed transfer stays on them, marked. What counts as
     | help that reached a family (ImpactIndicators::DISBURSED_STATUSES, which the
     | public strip reads too) leaves `disputed` out.
     */
    public const TRANSFERRED = ['executed', 'received', 'disputed', 'reconciled'];

    /**
     * T-474 — the status as a person reads it. A disputed line says «عاد
     * للمالية» only once the desk has actually handed it back (T-214).
     */
    public function statusLabel(): string
    {
        if ($this->status === 'disputed' && $this->returned_to_treasurer_at !== null) {
            return __('sanabel.disbursement.disputed_returned');
        }

        return __('sanabel.disbursement.statuses.'.$this->status);
    }

    /** Transferred, and waiting on the household to say it arrived. */
    public function awaitsBeneficiary(): bool
    {
        return $this->status === 'executed';
    }

    /**
     * Still waiting, and the window has run out. The association's rule of
     * 8 October: silence is followed up, never read as a confirmation and
     * never allowed to close the payment by itself.
     */
    public function awaitsAndIsOverdue(): bool
    {
        return $this->awaitsBeneficiary() && $this->escalated_at !== null;
    }

    /*
     | T-324 — the funding lines that paid for this one. The rows existed and
     | the relation did not, so reading «which donations paid this» meant a
     | query written out at every call site.
     */
    public function fundings(): HasMany
    {
        return $this->hasMany(DisbursementFunding::class);
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(DisbursementOrder::class, 'disbursement_order_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }

    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }
}
