<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * T-432 — a question put to the sharia committee, and its written answer.
 *
 * The question is fixed once it is put: its text, what it is about and who
 * put it. The answer is written once, by a member of the committee who did
 * not put the question. A correction of either is a new referral.
 *
 * What it is about is shown as a reference and nothing more — a file
 * number, a campaign's number and title, a complaint's number. The family
 * behind a file number is not opened to the committee by being linked here.
 */
class ShariaReferral extends Model
{
    use Auditable, SoftDeletes;

    protected $table = 'sharia_referrals';

    /** What a referral may be about, and the word each kind is known by. */
    public const LINKABLE = [
        Beneficiary::class => 'beneficiary',
        Campaign::class => 'campaign',
        Complaint::class => 'complaint',
    ];

    protected $fillable = ['subject_ar', 'body_ar', 'linked_type', 'linked_id', 'referred_by'];

    protected $casts = ['opined_at' => 'datetime'];

    protected $attributes = ['status' => 'open'];

    private const QUESTION = ['subject_ar', 'body_ar', 'linked_type', 'linked_id', 'referred_by'];

    private const ANSWER = ['status', 'opinion_ar', 'opinion_by', 'opined_at'];

    protected static function booted(): void
    {
        static::creating(function (ShariaReferral $r) {
            $r->referred_by ??= Auth::id();

            if ($r->linked_type === null) {
                return;
            }

            if (! array_key_exists($r->linked_type, self::LINKABLE)) {
                throw new \RuntimeException(__('sanabel.sharia_referral.link_not_allowed'));
            }

            // A confidential complaint's walls (T-257, T-422) know nothing of
            // this table, so it is not linked at all.
            if ($r->linked_type === Complaint::class
                && Complaint::withTrashed()->whereKey($r->linked_id)->value('is_confidential')) {
                throw new \RuntimeException(__('sanabel.sharia_referral.link_not_allowed'));
            }
        });

        static::updating(function (ShariaReferral $r) {
            if ($r->isDirty(self::QUESTION)) {
                throw new \RuntimeException(__('sanabel.sharia_referral.question_locked'));
            }

            if ($r->getOriginal('status') === 'answered' && $r->isDirty(self::ANSWER)) {
                throw new \RuntimeException(__('sanabel.sharia_referral.opinion_locked'));
            }
        });
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    public function opinionBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opinion_by');
    }

    public function linked(): MorphTo
    {
        return $this->morphTo('linked')->withTrashed();
    }

    /** The linked record as plain text: never a link, never a name. */
    public function linkedReference(): string
    {
        $linked = $this->linked_type ? $this->linked : null;

        return match (true) {
            $linked instanceof Beneficiary => (string) $linked->file_number,
            $linked instanceof Campaign => trim($linked->reference_no.' — '.$linked->title_ar, ' —'),
            $linked instanceof Complaint => (string) $linked->reference_no,
            default => __('sanabel.sharia_referral.linked_none'),
        };
    }

    /** The committee's answer, written once. */
    public function recordOpinion(User $by, string $text): self
    {
        $text = trim($text);

        if ($text === '') {
            throw new \RuntimeException(__('sanabel.sharia_referral.opinion_required'));
        }

        return DB::transaction(function () use ($by, $text) {
            /** @var self $fresh */
            $fresh = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($fresh->status !== 'open') {
                throw new \RuntimeException(__('sanabel.sharia_referral.already_answered'));
            }

            if (! $by->can('opine', $fresh)) {
                throw new \RuntimeException(__('sanabel.sharia_referral.not_allowed'));
            }

            $fresh->forceFill([
                'status' => 'answered',
                'opinion_ar' => $text,
                'opinion_by' => $by->getKey(),
                'opined_at' => now(),
            ])->save();

            return $this->setRawAttributes($fresh->getAttributes(), true);
        });
    }
}
