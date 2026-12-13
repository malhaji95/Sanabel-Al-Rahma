<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRegion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-437 — one account, one rule, one window: an unusual pattern, told.
 *
 * Raised by the system (UnusualBehaviour), never by a person, and blocks
 * nothing. Not Auditable: a row the system raises would otherwise be logged
 * with its own subject as the actor. The suspension made from it is audited
 * where it is made.
 */
class BehaviourAlert extends Model
{
    use BelongsToRegion;

    public const RULES = ['national_id_searches', 'new_files'];

    protected $fillable = [
        'user_id', 'region_id', 'rule', 'window_start', 'window_end', 'count', 'threshold',
    ];

    protected $casts = [
        'window_start' => 'datetime',
        'window_end' => 'datetime',
        'suspended_at' => 'datetime',
        'count' => 'integer',
        'threshold' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }
}
