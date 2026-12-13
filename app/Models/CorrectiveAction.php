<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-427 — «إجراءات تصحيحية»: what a complaint's decision leaves for somebody
 * to do, and by when.
 *
 * Who added it and when it was done are on the row itself. Not Auditable on
 * purpose: the audit screen hides a complaint's rows from the person it is
 * about and from a reader without the confidential key, and it knows nothing
 * of this table, so audit rows here would reopen that door. Nothing deletes
 * one.
 */
class CorrectiveAction extends Model
{
    use TracksCreator;

    protected $fillable = [
        'complaint_id', 'description_ar', 'owner_id', 'due_on', 'done_at', 'created_by',
    ];

    protected $casts = [
        'due_on' => 'date',
        'done_at' => 'datetime',
    ];

    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
