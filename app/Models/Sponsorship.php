<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use App\Services\SponsorshipService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Sponsorship extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $fillable = [
        'donor_id', 'beneficiary_id', 'amount', 'currency', 'start_date', 'end_date', 'status', 'created_by',
        // T-238 — which member of the household this sponsorship is for.
        'household_member_id',
        // T-485 — who brought the sponsorship, and when (answer 3: twelve months).
        'ambassador_id', 'ambassador_attributed_at',
    ];

    protected $casts = [
        'start_date' => 'date', 'end_date' => 'date', 'amount' => 'integer',
        'ambassador_attributed_at' => 'datetime',
    ];

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    /**
     * T-238 — the member this sponsorship is for, where it is for one.
     *
     * Null means the sponsorship is of the household as a whole, which is
     * what every row written before 3 November means.
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(HouseholdMember::class, 'household_member_id');
    }

    /**
     * T-366 — in the order a person reads months.
     *
     * The relation had no ordering, so the rows came back in whatever order
     * the database happened to hold them. A sponsorship's months are a list
     * somebody reads from January down, and «May, June, January» is a list
     * that reads as a mistake in the data.
     *
     * Found by the suite: the same six months came back in a different order
     * on one run, which is the shape of a bug that would have reached a donor
     * long before it reached a test again.
     */
    public function installments(): HasMany
    {
        return $this->hasMany(SponsorshipInstallment::class)->orderBy('period');
    }

    /*
     | T-419 — where a sponsorship may go from where it is.
     |
     | The status was a free select on the edit screen, and the policy asked
     | only for the 'donate' key, so any holder could set any status: a
     | sponsorship the system had marked lapsed after three unpaid months
     | could be clicked back to active with nothing paid. The phase-two text
     | asks for every transition to have conditions and an owner, and for
     | unauthorised jumps to be refused (آلة الحالة الكاملة … منع القفز).
     |
     |   active    → lapsed (the system, on missed months), completed, cancelled
     |   lapsed    → active (the donor resumed), completed, cancelled
     |   completed, cancelled — final.
     */
    public const TRANSITIONS = [
        'active' => ['lapsed', 'completed', 'cancelled'],
        'lapsed' => ['active', 'completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    /** The statuses this sponsorship may be set to from where it stands, its own included. */
    public function reachableStatuses(): array
    {
        $from = $this->getOriginal('status') ?? 'active';
        $to = self::TRANSITIONS[$from] ?? [];

        // T-422 — back to active only when what lapsed it has been paid.
        if ($from === 'lapsed' && ! app(SponsorshipService::class)->mayResume($this)) {
            $to = array_diff($to, ['active']);
        }

        return array_values(array_unique([$from, ...$to]));
    }

    /** Start and end date are both required (rule 8). */
    protected static function booted(): void
    {
        static::saving(function (self $m) {
            /*
             | T-422 — a sponsorship begins active. Every path that opens one
             | (the service, the orphans screen, the seeder) says so; a row
             | born lapsed or completed would skip the transitions below.
             */
            if (! $m->exists && filled($m->status) && $m->status !== 'active') {
                throw new \RuntimeException(__('sanabel.sponsorship.must_start_active'));
            }

            // T-419 — a status changes only along TRANSITIONS, by any path.
            if ($m->exists && $m->isDirty('status')) {
                $from = (string) $m->getOriginal('status');
                $to = (string) $m->status;

                if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                    throw new \RuntimeException(__('sanabel.sponsorship.transition_refused', [
                        'from' => __('sanabel.sponsorship_status.'.$from),
                        'to' => __('sanabel.sponsorship_status.'.$to),
                    ]));
                }

                if ($from === 'lapsed' && $to === 'active'
                    && ! app(SponsorshipService::class)->mayResume($m)) {
                    throw new \RuntimeException(__('sanabel.sponsorship.resume_unpaid'));
                }
            }

            if (blank($m->start_date) || blank($m->end_date)) {
                throw new \RuntimeException(__('sanabel.sponsorships.end_date_required'));
            }

            /*
             | T-238 — a sponsorship may only name a member of the family it
             | sponsors. The two columns are filled by two different screens
             | and nothing else compares them, so the wrong pair would read
             | as a perfectly ordinary row: the family's coverage would count
             | money that was pledged for a child in another house.
             */
            if (filled($m->household_member_id)) {
                $belongs = HouseholdMember::withTrashed()
                    ->whereKey($m->household_member_id)
                    ->where('beneficiary_id', $m->beneficiary_id)
                    ->exists();

                if (! $belongs) {
                    throw new \RuntimeException(__('sanabel.sponsorships.member_not_in_household'));
                }
            }
        });
    }
}
