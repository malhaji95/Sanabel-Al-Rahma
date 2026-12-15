<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-487 — one skill a volunteer offers, and whether «مسؤول البيانات» has
 * checked it, until when (ت17: «تُطلب أدلة المهارات الحساسة وتحدد صلاحيتها»).
 */
class VolunteerSkill extends Model
{
    use Auditable, SoftDeletes;

    protected $fillable = ['volunteer_id', 'skill'];

    protected $casts = [
        'verified_at' => 'datetime',
        'valid_until' => 'date',
    ];

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(Volunteer::class);
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** Verified, and still in date on the given day when it carries an end. */
    public function verifiedOn(\DateTimeInterface $day): bool
    {
        return $this->verified_at !== null
            && ($this->valid_until === null || $this->valid_until->endOfDay()->greaterThanOrEqualTo($day));
    }
}
