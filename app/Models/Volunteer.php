<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToRegion;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-487 — a volunteer's profile (ت17), behind a public account.
 *
 * Not a role: a volunteer signs in with the platform's public account and
 * this row says what they offer and where the association stands on it.
 * Written through VolunteerRegistration only.
 */
class Volunteer extends Model
{
    use Auditable, BelongsToRegion, SoftDeletes, TracksCreator;

    public const STATUSES = ['pending', 'accepted', 'rejected', 'suspended'];

    protected $fillable = [
        'user_id', 'name_ar', 'phone_encrypted', 'phone_hash', 'region_id', 'birth_year', 'can_travel',
        'profession_ar', 'experience_ar', 'qualification_ar', 'weekly_hours', 'monthly_hours',
        'availability_json', 'consent_at', 'consent_version', 'status', 'created_by',
    ];

    protected $hidden = ['phone_encrypted', 'phone_hash', 'phone_code_hash'];

    protected $casts = [
        'phone_encrypted' => 'encrypted',
        'phone_verified_at' => 'datetime',
        'phone_code_expires_at' => 'datetime',
        'phone_code_attempts' => 'integer',
        'birth_year' => 'integer',
        'can_travel' => 'boolean',
        'weekly_hours' => 'integer',
        'monthly_hours' => 'integer',
        'availability_json' => 'array',
        'consent_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    /** The phone, its hash and the code's hash stay out of the log (rule 10). */
    protected function auditRedactedKeys(): array
    {
        return array_merge($this->auditRedacted, ['phone_hash', 'phone_code_hash']);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function skills(): HasMany
    {
        return $this->hasMany(VolunteerSkill::class);
    }

    /** T-489 — the opportunities this volunteer asked for. */
    public function applications(): HasMany
    {
        return $this->hasMany(VolunteerApplication::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function phoneVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'phone_verified_by');
    }

    public function phoneVerified(): bool
    {
        return $this->phone_verified_at !== null;
    }

    /**
     * ت17 — «لا تكفي مشاركة الهاتف لدمج شخصين». A flag beside each row, one
     * query for the page: another volunteer, or a donor on another account,
     * carries the same phone. Nothing is merged; «مسؤول البيانات» looks.
     */
    public function scopeWithSharedPhoneFlag(Builder $query): Builder
    {
        return $query->select('volunteers.*')->selectRaw(
            '(CASE WHEN EXISTS (SELECT 1 FROM volunteers other_volunteers'
            .' WHERE other_volunteers.phone_hash = volunteers.phone_hash'
            .' AND other_volunteers.id <> volunteers.id AND other_volunteers.deleted_at IS NULL)'
            .' OR EXISTS (SELECT 1 FROM donors WHERE donors.phone_hash = volunteers.phone_hash'
            .' AND (donors.user_id IS NULL OR donors.user_id <> volunteers.user_id))'
            .' THEN 1 ELSE 0 END) AS shared_phone'
        );
    }
}
