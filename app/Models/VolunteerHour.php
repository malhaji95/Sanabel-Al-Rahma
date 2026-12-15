<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-489 — the time a volunteer gave on one accepted application (ت21),
 * recorded by the path's officer and reviewed by «مسؤول البيانات», never by
 * the same hand.
 */
class VolunteerHour extends Model
{
    use Auditable, SoftDeletes;

    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = ['application_id', 'started_at', 'ended_at', 'minutes', 'source', 'recorded_by', 'status'];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'minutes' => 'integer',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(VolunteerApplication::class, 'application_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** The hours, to one decimal, as a person reads them. */
    public function hoursLabel(): string
    {
        return rtrim(rtrim(number_format($this->minutes / 60, 1, '.', ''), '0'), '.');
    }
}
