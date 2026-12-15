<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToRegion;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-489 — an opportunity the association publishes (ت18): a public place in
 * a locality, a time, a number of seats and, at most, one skill. Never a
 * family's home, never a campaign or a budget (those are ت02/ت08, not built).
 */
class VolunteerOpportunity extends Model
{
    use Auditable, BelongsToRegion, SoftDeletes, TracksCreator;

    public const STATUSES = ['draft', 'published', 'closed', 'cancelled'];

    protected $fillable = [
        'title_ar', 'description_ar', 'region_id', 'place_ar', 'starts_at', 'ends_at', 'seats', 'skill', 'status', 'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'published_at' => 'datetime',
        'seats' => 'integer',
    ];

    public function applications(): HasMany
    {
        return $this->hasMany(VolunteerApplication::class, 'opportunity_id');
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function acceptedCount(): int
    {
        return $this->applications()->where('status', 'accepted')->count();
    }

    public function hasStarted(): bool
    {
        return $this->starts_at->lessThanOrEqualTo(now());
    }
}
