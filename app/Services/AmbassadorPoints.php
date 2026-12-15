<?php

namespace App\Services;

use App\Models\Ambassador;
use App\Models\AmbassadorPoint;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\DonationAssignment;
use App\Models\DonationRefund;
use App\Models\Donor;
use App\Models\Setting;
use App\Models\Sponsorship;
use App\Models\SponsorshipInstallment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * T-485 — سفير سنابل الوفاء: the points engine (V4.1 §09, §10, §13, §14, and
 * the association's answers of 15 December, docs/07-decisions.md T-468).
 *
 * Three sources, each worked out per donor and never per donation:
 *
 *   · financial — for each donor, ambassador and month, A is the net amount
 *     the donor gave through that ambassador that month, and
 *     n = floor(A / 1000), P = min(600, 10 × min(n, 30) + max(0, n − 30));
 *   · reach — 10 points once per donor, ambassador and year, when the net
 *     given through them in the year reaches 1,000;
 *   · new — 20 points once per donor, whichever ambassador («مرة مؤسسيًا»),
 *     to the ambassador the donor's first confirmed donation came through,
 *     when everything the donor gave the association in the thirty days from
 *     that confirmation reaches 1,000, whoever brought the rest.
 *
 * Net is `Donation::heldAmount()`: a refund or a reversal comes off the
 * original donation, in the original's own period (§14 «الاسترداد … يعيدان
 * حساب الفترة الأصلية»). Every amount is stored in SYP as new lira (T-343), so
 * A is the stored figure and the rate fixed at confirmation is 1; no fee is
 * recorded on money coming in, so a fee counts neither for nor against A.
 *
 * Nothing is ever edited. `recomputeDonor()` works out what each key should
 * hold and writes only the difference as a new row — which is what makes it
 * safe to run a hundred times on the same event («تكرار الحدث 100 مرة»). A
 * key that already has rows keeps the rule its first row was written under.
 *
 * Answer (2): a point is pending and settles thirty days after the donor's
 * first confirmed donation. Points taken back are a negative row and are
 * never held: the part that comes off approved points is approved at once,
 * and only the part that cancels points still pending is written pending
 * beside them, to settle with them.
 */
class AmbassadorPoints
{
    /** Months and years are the association's own calendar. */
    public const TZ = 'Asia/Damascus';

    private const RULE_KEYS = [
        'unit', 'points_per_unit', 'full_rate_units', 'monthly_cap',
        'reach_points', 'reach_threshold', 'new_points', 'new_threshold', 'new_window_days',
        'settle_days', 'instalment_months',
    ];

    /** The rule in force today, read from the settings screen. */
    public static function rule(): array
    {
        $rule = [];

        foreach (self::RULE_KEYS as $key) {
            $rule[$key] = (int) Setting::value('ambassador_'.$key, config('sanabel.setting_defaults.ambassador_'.$key));
        }

        $rule['unit'] = max(1, $rule['unit']);

        return $rule;
    }

    /** §09 — P = min(cap, per_unit × min(n, full) + max(0, n − full)), n = floor(A / unit). */
    public static function financialPoints(int $net, array $rule): int
    {
        $n = intdiv(max(0, $net), max(1, (int) $rule['unit']));
        $full = (int) $rule['full_rate_units'];

        return min((int) $rule['monthly_cap'], (int) $rule['points_per_unit'] * min($n, $full) + max(0, $n - $full));
    }

    /**
     * The donor's confirmed money, each donation with the ambassador it counts
     * for (or none), its net amount, and when it was confirmed.
     *
     * An instalment of a sponsorship an ambassador brought counts for them for
     * `instalment_months` from the day the sponsorship was taken (answer 3),
     * whatever tag the paying transfer carries. Self-giving and the unknown
     * donor count for nobody.
     *
     * @return Collection<int, array{id:int, ambassador_id:?int, held:int, at:Carbon, campaign_id:?int}>
     */
    public function attributions(Donor $donor, ?int $instalmentMonths = null): Collection
    {
        $instalmentMonths ??= self::rule()['instalment_months'];

        $donations = Donation::query()
            ->where('donor_id', $donor->getKey())
            ->whereNull('reversal_of_id')
            ->whereIn('status', ['verified', 'reversed'])
            ->whereNotNull('verified_at')
            ->select(['donations.id', 'donations.verified_at', 'donations.campaign_id'])
            ->addSelect(DB::raw('('.Donation::heldAmount()->getValue(DB::connection()->getQueryGrammar()).') as held'))
            ->orderBy('verified_at')->orderBy('id')
            ->get();

        if ($donations->isEmpty()) {
            return collect();
        }

        $ids = $donations->pluck('id')->all();

        $tags = DonationAssignment::query()
            ->where('kind', DonationAssignment::AMBASSADOR)
            ->where('subject_type', Ambassador::class)
            ->whereIn('donation_id', $ids)
            ->pluck('subject_id', 'donation_id');

        $instalments = SponsorshipInstallment::query()
            ->whereIn('donation_id', $ids)
            ->where('status', 'paid')
            ->get(['donation_id', 'sponsorship_id'])
            ->keyBy('donation_id');

        $sponsorships = Sponsorship::withTrashed()
            ->whereIn('id', $instalments->pluck('sponsorship_id')->unique())
            ->whereNotNull('ambassador_id')
            ->get(['id', 'ambassador_id', 'ambassador_attributed_at'])
            ->keyBy('id');

        $ambassadorIds = $tags->values()->merge($sponsorships->pluck('ambassador_id'))->unique()->all();
        $ambassadors = Ambassador::withTrashed()->whereIn('id', $ambassadorIds)->get()->keyBy('id');

        return $donations->map(function (Donation $donation) use ($donor, $tags, $instalments, $sponsorships, $ambassadors, $instalmentMonths) {
            $at = Carbon::parse($donation->verified_at);
            $ambassadorId = $tags[$donation->id] ?? null;

            $sponsorship = isset($instalments[$donation->id])
                ? $sponsorships->get($instalments[$donation->id]->sponsorship_id)
                : null;

            if ($sponsorship && $sponsorship->ambassador_attributed_at
                && $at->lessThan($sponsorship->ambassador_attributed_at->copy()->addMonths($instalmentMonths))) {
                $ambassadorId = $sponsorship->ambassador_id;
            }

            $ambassador = $ambassadorId ? $ambassadors->get($ambassadorId) : null;

            // «لا نقاط للذاتي أو المجهول غير القابل للتمييز».
            if ($donor->is_unknown || ($ambassador && AmbassadorAttribution::isSelf($ambassador, $donor))) {
                $ambassadorId = null;
            }

            return [
                'id' => (int) $donation->id,
                'ambassador_id' => $ambassadorId ? (int) $ambassadorId : null,
                'held' => max(0, (int) $donation->held),
                'at' => $at,
                'campaign_id' => $donation->campaign_id ? (int) $donation->campaign_id : null,
            ];
        })->values();
    }

    /** Whether anything about this donor concerns an ambassador at all. */
    public function involves(Donor $donor): bool
    {
        return DonationAssignment::query()
            ->where('kind', DonationAssignment::AMBASSADOR)
            ->whereIn('donation_id', Donation::query()->where('donor_id', $donor->getKey())->select('id'))
            ->exists()
            || Sponsorship::withTrashed()->where('donor_id', $donor->getKey())->whereNotNull('ambassador_id')->exists()
            || AmbassadorPoint::query()->where('donor_id', $donor->getKey())->exists();
    }

    /**
     * What each key of this donor should hold, and the difference written.
     * Atomic, and safe to repeat: a second run with nothing changed writes
     * nothing. Returns how many rows were written.
     *
     * A difference found by the daily reconciliation is something a hook
     * missed (§14 «مطابقة يومية وإيقاف النتائج المتأثرة عند الفرق»): what it
     * adds is written pending with no `settles_at`, and the ambassador's
     * points are held until a person has looked at it and released them.
     */
    public function recomputeDonor(Donor $donor, string $reason = 'formula', ?int $correctionId = null): int
    {
        if (! $this->involves($donor)) {
            return 0;
        }

        return DB::transaction(function () use ($donor, $reason, $correctionId) {
            // One recomputation per donor at a time (rule 6).
            $donor = Donor::query()->whereKey($donor->getKey())->lockForUpdate()->first();

            if ($donor === null) {
                return 0;
            }

            $current = self::rule();
            $existing = AmbassadorPoint::query()
                ->where('donor_id', $donor->getKey())
                ->whereIn('source', AmbassadorPoint::FORMULA_SOURCES)
                ->orderBy('id')
                ->get()
                ->groupBy(fn (AmbassadorPoint $p) => self::key($p->ambassador_id, $p->source, $p->period));

            // «بسعرها وقاعدتها» — a key keeps the rule it was first written under.
            $ruleFor = fn (string $key) => $existing->get($key)?->first()?->basis_json['rule'] ?? $current;

            $items = $this->attributions($donor, $current['instalment_months']);
            $targets = $this->targets($items, $ruleFor);

            // Answer (2): thirty days from the donor's first confirmed
            // donation — the first one, whatever is still held on it.
            $first = $items->first();
            $settlesAt = $first
                ? $first['at']->copy()->addDays($current['settle_days'])
                : now();

            if ($settlesAt->lessThan(now())) {
                $settlesAt = now();
            }

            $reconciling = $reason === 'reconciliation';

            // «مرة مؤسسيًا» — one new-donor bonus per donor, ever, whichever
            // ambassador it went to. The database holds it too.
            $bonusGiven = $existing->flatten(1)
                ->contains(fn (AmbassadorPoint $p) => $p->source === AmbassadorPoint::NEW && $p->points > 0);

            $written = 0;
            $affected = [];

            foreach ($existing->keys()->merge(array_keys($targets))->unique() as $key) {
                $rows = $existing->get($key, collect());
                $target = $targets[$key] ?? null;
                $diff = ($target['points'] ?? 0) - (int) $rows->sum('points');

                if ($diff === 0) {
                    continue;
                }

                [$ambassadorId, $source, $period] = explode('|', $key);

                // A bonus once given — and once taken back — is not given again.
                if ($source === AmbassadorPoint::NEW && $diff > 0 && $bonusGiven) {
                    continue;
                }

                $line = [
                    'ambassador_id' => (int) $ambassadorId,
                    'donor_id' => $donor->getKey(),
                    'source' => $source,
                    'period' => $period,
                    'reason' => $reason,
                    'basis_json' => ($target['basis'] ?? ['net' => 0, 'donations' => [], 'rule' => $ruleFor($key)])
                        + ($reconciling ? ['settles_after' => $settlesAt->toIso8601String()] : []),
                    'correction_id' => $correctionId,
                ];

                $pending = $rows->where('status', AmbassadorPoint::PENDING);

                if ($diff > 0) {
                    $parts = [[$diff, false]];
                } else {
                    /*
                     | Points taken back are never held (a hold, a suspension
                     | or held money stops points being given, not taken).
                     | What cancels points still pending in this key is
                     | written pending beside them and settles with them, so
                     | the pending figure never goes below nothing; the rest
                     | comes off the approved points at once.
                     */
                    $pendingCut = max($diff, -max(0, (int) $pending->sum('points')));
                    $parts = [[$pendingCut, false], [$diff - $pendingCut, true]];
                }

                foreach ($parts as [$points, $approveNow]) {
                    if ($points === 0) {
                        continue;
                    }

                    $settles = $reconciling ? null : ($points < 0 ? $pending->max('settles_at') : $settlesAt);

                    AmbassadorPoint::create($line + [
                        'points' => $points,
                        'status' => $approveNow ? AmbassadorPoint::APPROVED : AmbassadorPoint::PENDING,
                        'settles_at' => $approveNow ? null : $settles,
                        'approved_at' => $approveNow ? now() : null,
                    ]);

                    $written++;
                }

                if ($source === AmbassadorPoint::NEW && $diff > 0) {
                    $bonusGiven = true;
                }

                $affected[(int) $ambassadorId] = (int) $ambassadorId;
            }

            if ($reconciling && $affected !== []) {
                $this->holdForReview($affected);
            }

            return $written;
        });
    }

    /**
     * Approves the pending points whose thirty days have passed (answer 2),
     * unless something holds them:
     *
     *   · the ambassador is suspended or closed, or under a points hold
     *     (§03 «الإيقاف … يعلق النقاط محل المراجعة»), a daily reconciliation's
     *     hold among them;
     *   · a refund is being prepared against money the row was worked out from;
     *   · the money is a late or excess transfer: confirmed after its campaign
     *     had already reached its goal, and the association has not yet
     *     settled that campaign (§07 «الحوالة الزائدة أو المتأخرة … تعلق
     *     نقاطها حتى الحسم»).
     *
     * A key (one donor, ambassador, source and period) settles whole or not
     * at all, so that points taken back while still pending settle with the
     * points they cancel and never on their own.
     *
     * Returns the ambassadors whose approved points moved.
     *
     * @return array<int,int>
     */
    public function settleDue(): array
    {
        $keys = AmbassadorPoint::query()
            ->where('status', AmbassadorPoint::PENDING)
            ->orderBy('id')
            ->get()
            ->groupBy(fn (AmbassadorPoint $p) => $p->donor_id.'|'.self::key($p->ambassador_id, $p->source, $p->period))
            ->filter(fn (Collection $rows) => $rows->every(fn (AmbassadorPoint $p) => ! self::settlesBy($p)->isFuture()));

        if ($keys->isEmpty()) {
            return [];
        }

        $due = $keys->flatten(1);
        $ambassadors = Ambassador::withTrashed()->whereIn('id', $due->pluck('ambassador_id')->unique())->get()->keyBy('id');
        $donationIds = $due->flatMap(fn (AmbassadorPoint $p) => (array) ($p->basis_json['donations'] ?? []))->unique()->values();

        $refunding = DonationRefund::query()
            ->whereIn('donation_id', $donationIds)
            ->whereIn('status', ['prepared', 'approved'])
            ->pluck('donation_id')
            ->flip();

        $overGoal = $this->lateOverGoal($donationIds);

        $moved = [];

        foreach ($keys as $rows) {
            $ambassador = $ambassadors->get($rows->first()->ambassador_id);

            if (! $ambassador || ! $ambassador->isActive() || $ambassador->pointsHeld()) {
                continue;
            }

            $held = $rows->contains(fn (AmbassadorPoint $p) => collect((array) ($p->basis_json['donations'] ?? []))
                ->contains(fn ($id) => isset($refunding[$id]) || isset($overGoal[$id])));

            if ($held) {
                continue;
            }

            foreach ($rows as $point) {
                $point->status = AmbassadorPoint::APPROVED;
                $point->approved_at = now();
                $point->save();
            }

            $moved[$ambassador->getKey()] = $ambassador->getKey();
        }

        return array_values($moved);
    }

    /** Every donor with attributed money in the last thirteen months, or points still pending. */
    public function donorsToReconcile(): Collection
    {
        $since = now()->subMonths(13);

        $tagged = Donation::query()
            ->whereIn('id', DonationAssignment::query()->where('kind', DonationAssignment::AMBASSADOR)->select('donation_id'))
            ->where('verified_at', '>=', $since)
            ->distinct()
            ->pluck('donor_id');

        $sponsored = Sponsorship::withTrashed()->whereNotNull('ambassador_id')
            ->where('ambassador_attributed_at', '>=', $since->copy()->subMonths(12))
            ->distinct()->pluck('donor_id');

        $pending = AmbassadorPoint::query()->where('status', AmbassadorPoint::PENDING)->distinct()->pluck('donor_id');

        return $tagged->merge($sponsored)->merge($pending)->unique()->values();
    }

    /** «ambassador|source|period». */
    public static function key(int|string $ambassadorId, string $source, string $period): string
    {
        return $ambassadorId.'|'.$source.'|'.$period;
    }

    /**
     * What each key should hold, from the donor's attributed money.
     *
     * @return array<string, array{points:int, basis:array}>
     */
    private function targets(Collection $items, \Closure $ruleFor): array
    {
        $targets = [];
        $attributed = $items->whereNotNull('ambassador_id');

        // Financial: per ambassador and Damascus month.
        foreach ($attributed->groupBy(fn ($i) => $i['ambassador_id'].'|'.self::local($i['at'])->format('Y-m')) as $group => $rows) {
            [$ambassadorId, $month] = explode('|', $group);
            $key = self::key($ambassadorId, AmbassadorPoint::FINANCIAL, $month);
            $rule = $ruleFor($key);
            $net = (int) $rows->sum('held');

            $targets[$key] = [
                'points' => self::financialPoints($net, $rule),
                'basis' => ['net' => $net, 'n' => intdiv($net, max(1, (int) $rule['unit'])),
                    'donations' => $rows->pluck('id')->all(), 'rule' => $rule],
            ];
        }

        // Reach: per ambassador and Damascus year.
        foreach ($attributed->groupBy(fn ($i) => $i['ambassador_id'].'|'.self::local($i['at'])->format('Y')) as $group => $rows) {
            [$ambassadorId, $year] = explode('|', $group);
            $key = self::key($ambassadorId, AmbassadorPoint::REACH, $year);
            $rule = $ruleFor($key);
            $net = (int) $rows->sum('held');

            $targets[$key] = [
                'points' => $net >= (int) $rule['reach_threshold'] ? (int) $rule['reach_points'] : 0,
                'basis' => ['net' => $net, 'donations' => $rows->pluck('id')->all(), 'rule' => $rule],
            ];
        }

        // New: the ambassador of the donor's first confirmed donation, on
        // everything the donor gave in the window, whoever brought it. The
        // first is the first, whatever a refund or a reversal later left on
        // it: the key's day never moves, and nobody else's donation becomes
        // the first in its place.
        $first = $items->first();

        if ($first !== null && $first['ambassador_id'] !== null) {
            $key = self::key($first['ambassador_id'], AmbassadorPoint::NEW, self::local($first['at'])->format('Y-m-d'));
            $rule = $ruleFor($key);
            $until = $first['at']->copy()->addDays((int) $rule['new_window_days']);
            $window = $items->filter(fn ($i) => $i['at']->lessThanOrEqualTo($until));
            $net = (int) $window->sum('held');

            $targets[$key] = [
                'points' => $net >= (int) $rule['new_threshold'] ? (int) $rule['new_points'] : 0,
                'basis' => ['net' => $net, 'donations' => $window->pluck('id')->all(), 'rule' => $rule],
            ];
        }

        return $targets;
    }

    /**
     * §07 — of these donations, the late or excess transfers still waiting
     * on the association: each was confirmed when its campaign's confirmed
     * money had already reached the goal, and the campaign is neither
     * completed nor cancelled. Completing or cancelling a campaign is the
     * decision its surplus then follows (T-434: released to the general fund
     * by a person, or refunded), so that is where these points settle. The
     * money that reached the goal itself is not held.
     *
     * @return array<int, int> donation id => position, for isset()
     */
    private function lateOverGoal(Collection $donationIds): array
    {
        $byCampaign = Donation::query()->whereIn('id', $donationIds)->whereNotNull('campaign_id')
            ->pluck('campaign_id', 'id');

        if ($byCampaign->isEmpty()) {
            return [];
        }

        $campaigns = Campaign::query()
            ->whereIn('id', $byCampaign->unique()->values())
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->get()
            ->reject(fn (Campaign $c) => $c->isOpenEnded());

        $late = [];

        foreach ($campaigns as $campaign) {
            // The campaign's confirmed money in the order it was confirmed:
            // a donation, then its reversal or refund rows taking it back.
            $moves = DonationAllocation::query()
                ->where('donation_allocations.campaign_id', $campaign->getKey())
                ->join('donations', 'donations.id', '=', 'donation_allocations.donation_id')
                ->whereIn('donations.status', ['verified', 'reversed'])
                ->whereNotNull('donations.verified_at')
                ->whereNull('donations.deleted_at')
                ->orderBy('donations.verified_at')->orderBy('donations.id')
                ->get(['donations.id', 'donations.reversal_of_id', 'donation_allocations.amount'])
                ->groupBy('id');

            $raised = 0;

            foreach ($moves as $id => $rows) {
                $amount = (int) $rows->sum('amount');

                if ($rows->first()->reversal_of_id !== null) {
                    $raised -= $amount;

                    continue;
                }

                if ($raised >= (int) $campaign->goal_amount && (int) ($byCampaign[$id] ?? 0) === (int) $campaign->getKey()) {
                    $late[(int) $id] = (int) $id;
                }

                $raised += $amount;
            }
        }

        return $late;
    }

    /** When a pending line is due: its own day, or the day a reconciliation line would have had. */
    private static function settlesBy(AmbassadorPoint $point): Carbon
    {
        if ($point->settles_at !== null) {
            return $point->settles_at;
        }

        $after = $point->basis_json['settles_after'] ?? null;

        return $after ? Carbon::parse($after) : now();
    }

    /**
     * §14 «إيقاف النتائج المتأثرة عند الفرق» — the points hold of T-488,
     * placed by the reconciliation itself and released by a person.
     *
     * @param  array<int,int>  $ambassadorIds
     */
    private function holdForReview(array $ambassadorIds): void
    {
        foreach (Ambassador::withTrashed()->whereIn('id', $ambassadorIds)->whereNull('points_held_at')->get() as $ambassador) {
            $ambassador->update([
                'points_held_at' => now(),
                'points_held_by' => null,
                'points_hold_reason_ar' => __('sanabel.ambassador_points.reconciliation_hold'),
            ]);
        }
    }

    public static function local(Carbon $at): Carbon
    {
        return $at->copy()->setTimezone(self::TZ);
    }
}
