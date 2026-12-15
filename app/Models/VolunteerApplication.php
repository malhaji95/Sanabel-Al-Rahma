<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/** T-489 — one volunteer asking for one opportunity, and the answer (ت18). */
class VolunteerApplication extends Model
{
    use Auditable, SoftDeletes;

    public const STATUSES = ['pending', 'accepted', 'rejected', 'withdrawn'];

    protected $fillable = ['opportunity_id', 'volunteer_id', 'status'];

    protected $casts = ['decided_at' => 'datetime'];

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(VolunteerOpportunity::class, 'opportunity_id');
    }

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(Volunteer::class);
    }

    public function hours(): HasOne
    {
        return $this->hasOne(VolunteerHour::class, 'application_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
