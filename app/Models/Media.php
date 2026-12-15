<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Media extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $fillable = [
        'owner_type', 'owner_id', 'kind', 'storage_key', 'visibility', 'mime', 'size_bytes', 'content_hash',
        'scan_status', 'scanned_at', 'scan_note', 'uploaded_by', 'created_by',
    ];

    /*
     | T-357 — ت-٣: the legal hold.
     |
     | Not fillable. A hold is placed and released by the two methods below
     | and by nothing else: it is an exception to the strongest promise this
     | system makes to a family, and an exception that can be set by a mass
     | assignment somewhere is not an exception anybody is accountable for.
     */

    /*
     | T-58 (FILE-01) — where an upload stands.
     |
     |   clean    passed every check the system can run, and may be served
     |   pending  stored, waiting on a scanner outside the system
     |   rejected failed a check; kept, because rule 3 forbids erasing anything
     */
    public const CLEAN = 'clean';

    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
            'legal_hold_at' => 'datetime',
            'legal_hold_released_at' => 'datetime',
        ];
    }

    /**
     * Whether the law is holding this paper right now.
     *
     * Both ends are kept, so a released hold still reads as a hold that
     * happened. «Held» is the first set and the second not.
     */
    public function isUnderLegalHold(): bool
    {
        return $this->legal_hold_at !== null && $this->legal_hold_released_at === null;
    }

    public function scopeUnderLegalHold($query)
    {
        return $query->whereNotNull('legal_hold_at')->whereNull('legal_hold_released_at');
    }

    /**
     * Places the hold. The reason is typed, never chosen: this line is read
     * months later by somebody deciding whether it still stands.
     */
    public function placeLegalHold(User $actor, string $reasonAr): void
    {
        if (trim($reasonAr) === '') {
            throw new \RuntimeException(__('sanabel.document.hold_needs_a_reason'));
        }

        $this->forceFill([
            'legal_hold_at' => now(),
            'legal_hold_by' => $actor->getKey(),
            'legal_hold_reason_ar' => trim($reasonAr),
            'legal_hold_released_at' => null,
            'legal_hold_released_by' => null,
        ])->saveQuietly();

        $this->writeHoldAudit('legal_hold_placed', $actor, ['reason_ar' => trim($reasonAr)]);
    }

    /** Lets it go. The paper becomes ordinary again, and erasable. */
    public function releaseLegalHold(User $actor): void
    {
        if (! $this->isUnderLegalHold()) {
            return;
        }

        $this->forceFill([
            'legal_hold_released_at' => now(),
            'legal_hold_released_by' => $actor->getKey(),
        ])->saveQuietly();

        $this->writeHoldAudit('legal_hold_released', $actor, []);
    }

    /**
     * Its own line in the log, under its own name.
     *
     * `saveQuietly` above, so the ordinary «updated» row of the Auditable
     * trait does not say «a column changed» where the record should read
     * «the law is holding this» — and so the before/after of a hold is the
     * hold itself rather than two timestamps.
     */
    private function writeHoldAudit(string $action, User $actor, array $after): void
    {
        AuditLog::create([
            'actor_id' => $actor->getKey(),
            'actor_role' => $actor->role?->key,
            'action' => $action,
            'entity_type' => self::class,
            'entity_id' => $this->getKey(),
            'before_json' => null,
            'after_json' => $after + ['kind' => $this->kind],
        ]);
    }

    /**
     * What a family's file may carry. A controlled list rather than free
     * text, so the papers can be looked for later and a kind cannot quietly
     * become a second description of the household.
     */
    public const FAMILY_KINDS = [
        'identity', 'residence', 'lease', 'medical', 'debt', 'income',
        // T-69 — «شهادة وفاة الزوج», listed in the dossier's supporting
        // documents with no kind here to carry it.
        'death_certificate',
        // T-152 — «ولما يتم اختيار مطلقة يظهر خيار ارفاق صك الطلاق».
        'divorce_deed',
        // T-484 — required of an applicant who cares for minors, before the
        // file is approved.
        'guardianship_proof',
        'other',
    ];

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function owner()
    {
        return $this->morphTo(__FUNCTION__, 'owner_type', 'owner_id');
    }

    /** Only a file that has cleared its checks is ever handed out. */
    public function isServable(): bool
    {
        return $this->scan_status === self::CLEAN;
    }

    /** Private bucket only — there is no public media URL. */
    public function signedUrl(int $minutes = 5): string
    {
        if (! $this->isServable()) {
            throw new \RuntimeException(__('sanabel.document.not_cleared'));
        }

        return Storage::disk(config('sanabel.media_disk'))
            ->temporaryUrl($this->storage_key, now()->addMinutes($minutes));
    }
}
