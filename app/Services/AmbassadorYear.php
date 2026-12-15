<?php

namespace App\Services;

use App\Models\Ambassador;
use App\Models\AmbassadorAnnualResult;
use App\Models\AmbassadorPoint;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Models\Setting;
use App\Models\Sponsorship;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * T-488 — «التكريم السنوي» (V4.1 §12).
 *
 *   index /100 = 35 × min(1, annual financial ÷ 3,000) + 35 × min(1, new ÷ 50)
 *              + 20 × qualifying months ÷ 12 + 10 × min(1, returning ÷ 20)
 *
 *   · annual financial — the ambassador's approved financial points of the year;
 *   · new — donors whose new-donor bonus the ambassador holds for the year;
 *   · a qualifying month — at least one donor at 1,000 net with the ambassador;
 *   · returning — «هوية بلغت الحد في شهرين مختلفين لدى السفير».
 *
 * Ties: «الأكثر جددًا مؤهلين، ثم الأشهر المؤهلة، ثم الفريدين المؤهلين، ثم
 * تكريم مشترك» — equal on all four is the same rank.
 *
 * Awards: سفير العام (rank 1), الأثر المالي (most financial points), نشر الخير
 * (most new donors), الاستمرارية (most qualifying months) — shared on a tie.
 *
 * «إقفال 31 ديسمبر ومراجعة 30 يومًا»: a year may be closed from 31 January,
 * once; the rows are then what this screen reads, and they never change.
 */
class AmbassadorYear
{
    public const AWARDS = ['ambassador_of_year', 'financial_impact', 'spreading_good', 'continuity'];

    public function __construct(private readonly AmbassadorPoints $points) {}

    public static function setting(string $key): int
    {
        return (int) Setting::value('ambassador_'.$key, config('sanabel.setting_defaults.ambassador_'.$key));
    }

    /** The first day a year may be closed: 31 December plus thirty days of review. */
    public static function closableFrom(int $year): Carbon
    {
        return Carbon::create($year, 12, 31, 0, 0, 0, AmbassadorPoints::TZ)->addDays(31);
    }

    public function isClosed(int $year): bool
    {
        return AmbassadorAnnualResult::query()->where('year', $year)->exists();
    }

    /**
     * The year's lines, ranked: the stored ones once closed, worked out
     * otherwise.
     *
     * @return Collection<int, array>
     */
    public function results(int $year): Collection
    {
        if ($this->isClosed($year)) {
            return AmbassadorAnnualResult::query()->where('year', $year)->orderBy('rank')->orderBy('ambassador_id')->get()
                ->map(fn (AmbassadorAnnualResult $r) => [
                    'ambassador_id' => $r->ambassador_id,
                    'financial_points' => $r->financial_points,
                    'new_count' => $r->new_count,
                    'qualifying_months' => $r->qualifying_months,
                    'returning_count' => $r->returning_count,
                    'unique_qualified' => $r->unique_qualified,
                    'index_score' => $r->index_score,
                    'rank' => $r->rank,
                    'awards' => array_values(array_filter(explode(',', (string) $r->award))),
                    'consent' => $r->consent_at_close !== null,
                ]);
        }

        return $this->compute($year);
    }

    /** @return Collection<int, array> */
    public function compute(int $year): Collection
    {
        $threshold = self::setting('qualifying_threshold');
        $metrics = [];

        // Approved financial points and new donors of the year, from the ledger.
        $ledger = AmbassadorPoint::query()
            ->where('status', AmbassadorPoint::APPROVED)
            ->where('period', 'like', $year.'%')
            ->whereIn('source', [AmbassadorPoint::FINANCIAL, AmbassadorPoint::NEW])
            ->get(['ambassador_id', 'donor_id', 'source', 'points']);

        foreach ($ledger->groupBy('ambassador_id') as $ambassadorId => $rows) {
            $metrics[$ambassadorId]['financial_points'] = (int) $rows->where('source', AmbassadorPoint::FINANCIAL)->sum('points');
            $metrics[$ambassadorId]['new_count'] = $rows->where('source', AmbassadorPoint::NEW)->groupBy('donor_id')
                ->filter(fn ($r) => $r->sum('points') > 0)->count();
        }

        // Qualifying months, returning and unique qualified, from the money.
        foreach ($this->donorsOfYear($year) as $donor) {
            $months = $this->points->attributions($donor)
                ->whereNotNull('ambassador_id')
                ->filter(fn ($i) => AmbassadorPoints::local($i['at'])->year === $year)
                ->groupBy(fn ($i) => $i['ambassador_id'].'|'.AmbassadorPoints::local($i['at'])->format('m'))
                ->filter(fn ($rows) => $rows->sum('held') >= $threshold);

            foreach ($months->keys() as $key) {
                [$ambassadorId, $month] = explode('|', $key);
                $metrics[$ambassadorId]['months'][$month] = true;
                $metrics[$ambassadorId]['donors'][$donor->getKey()][$month] = true;
            }
        }

        $w = fn (string $k) => self::setting('index_'.$k);
        $consent = Ambassador::withTrashed()->whereIn('id', array_keys($metrics))->pluck('recognition_consent_at', 'id');

        $rows = collect($metrics)->map(function (array $m, $ambassadorId) use ($w, $consent) {
            $financial = (int) ($m['financial_points'] ?? 0);
            $new = (int) ($m['new_count'] ?? 0);
            $months = count($m['months'] ?? []);
            $donors = collect($m['donors'] ?? []);
            $returning = $donors->filter(fn (array $months) => count($months) >= 2)->count();
            $unique = $donors->count();

            $index = $w('weight_financial') * min(1, $financial / max(1, $w('financial_target')))
                + $w('weight_new') * min(1, $new / max(1, $w('new_target')))
                + $w('weight_months') * min(1, $months / max(1, $w('months_target')))
                + $w('weight_returning') * min(1, $returning / max(1, $w('returning_target')));

            return [
                'ambassador_id' => (int) $ambassadorId,
                'financial_points' => $financial,
                'new_count' => $new,
                'qualifying_months' => $months,
                'returning_count' => $returning,
                'unique_qualified' => $unique,
                'index_score' => (int) round($index * 100),
                'consent' => ($consent[$ambassadorId] ?? null) !== null,
            ];
        })->filter(fn (array $r) => $r['index_score'] > 0 || $r['unique_qualified'] > 0)->values();

        return $this->rank($rows);
    }

    /** Close the year, once, from 31 January. */
    public function close(int $year, User $by): int
    {
        if ($by->isReadOnly() || ! $by->can_('approve_ambassador_correction')) {
            throw new \RuntimeException(__('sanabel.ambassador_corrections.not_allowed'));
        }

        if (now()->lessThan(self::closableFrom($year))) {
            throw new \RuntimeException(__('sanabel.ambassador_year.too_early', ['date' => self::closableFrom($year)->toDateString()]));
        }

        return DB::transaction(function () use ($year, $by) {
            if (AmbassadorAnnualResult::query()->where('year', $year)->lockForUpdate()->exists()) {
                throw new \RuntimeException(__('sanabel.ambassador_year.already_closed'));
            }

            $rows = $this->compute($year);
            $consent = Ambassador::withTrashed()->whereIn('id', $rows->pluck('ambassador_id'))->pluck('recognition_consent_at', 'id');

            foreach ($rows as $row) {
                AmbassadorAnnualResult::create([
                    'year' => $year,
                    'ambassador_id' => $row['ambassador_id'],
                    'financial_points' => $row['financial_points'],
                    'new_count' => $row['new_count'],
                    'qualifying_months' => $row['qualifying_months'],
                    'returning_count' => $row['returning_count'],
                    'unique_qualified' => $row['unique_qualified'],
                    'index_score' => $row['index_score'],
                    'rank' => $row['rank'],
                    'award' => $row['awards'] === [] ? null : implode(',', $row['awards']),
                    'consent_at_close' => $consent[$row['ambassador_id']] ?? null,
                    'closed_by' => $by->getKey(),
                    'closed_at' => now(),
                ]);
            }

            return $rows->count();
        });
    }

    /**
     * Index, then the spec's three tie-breaks; equal on all four is one rank
     * («تكريم مشترك»). The awards follow, shared on a tie.
     */
    public function rank(Collection $rows): Collection
    {
        $order = fn (array $r) => [$r['index_score'], $r['new_count'], $r['qualifying_months'], $r['unique_qualified']];

        $sorted = $rows->sort(fn (array $a, array $b) => $order($b) <=> $order($a) ?: $a['ambassador_id'] <=> $b['ambassador_id'])->values();

        $rank = 0;
        $previous = null;

        $ranked = $sorted->map(function (array $row, int $i) use (&$rank, &$previous, $order) {
            if ($previous === null || $order($row) !== $previous) {
                $rank = $i + 1;
            }

            $previous = $order($row);

            return $row + ['rank' => $rank, 'awards' => []];
        });

        $best = fn (string $field) => (int) $ranked->max($field);

        return $ranked->map(function (array $row) use ($best) {
            if ($row['rank'] === 1 && $row['index_score'] > 0) {
                $row['awards'][] = 'ambassador_of_year';
            }

            foreach (['financial_impact' => 'financial_points', 'spreading_good' => 'new_count', 'continuity' => 'qualifying_months'] as $award => $field) {
                if ($row[$field] > 0 && $row[$field] === $best($field)) {
                    $row['awards'][] = $award;
                }
            }

            return $row;
        })->values();
    }

    /** Donors whose confirmed money an ambassador brought during the year. */
    private function donorsOfYear(int $year): Collection
    {
        /*
         | The Damascus year, bound as the instants the column holds. A date
         | is bound as its wall-clock text and stored in the application's
         | timezone, so the bounds are moved into it first — UTC on a server
         | set to UTC, unchanged on one set to Damascus.
         */
        $tz = (string) config('app.timezone', 'UTC');
        $from = Carbon::create($year, 1, 1, 0, 0, 0, AmbassadorPoints::TZ)->setTimezone($tz);
        $to = Carbon::create($year + 1, 1, 1, 0, 0, 0, AmbassadorPoints::TZ)->setTimezone($tz);

        $ids = Donation::query()
            ->whereIn('id', DonationAssignment::query()->where('kind', DonationAssignment::AMBASSADOR)->select('donation_id'))
            ->where('verified_at', '>=', $from)->where('verified_at', '<', $to)
            ->pluck('donor_id')
            ->merge(Sponsorship::withTrashed()->whereNotNull('ambassador_id')->pluck('donor_id'))
            ->unique();

        return Donor::query()->whereIn('id', $ids)->get();
    }
}
