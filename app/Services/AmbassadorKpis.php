<?php

namespace App\Services;

use App\Models\Ambassador;
use App\Models\AmbassadorAnnualResult;
use App\Models\AmbassadorPoint;
use App\Models\AmbassadorPointCorrection;
use App\Models\Complaint;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * T-488 — interface ج, «لوحة الإدارة», of V4.1:
 *
 *   النشطون / المستمرون / المتوقفون · المسجلون / المفعّلون / المنتجون ·
 *   الجدد / العائدون / الفريدون · صافي التبرعات حسب العملة ·
 *   التحويل / التركّز / تكلفة المسار · توزيع النقاط / التكريم السنوي ·
 *   المطابقة / سجل التدقيق / التصدير · الاعتراضات / حالات الاشتباه
 *
 * «كل مؤشر يحمل الفترة والتعريف وآخر تحديث». Each card is one query (or one
 * small group of them), its definition in Arabic beside it, and the hour it
 * was read. The money is the attributed confirmed money only (the tags), net
 * of refunds; no card names a donor.
 */
class AmbassadorKpis
{
    /** @return array<string, array{values: array, definition: string, period: string, updated_at: string}> */
    public function cards(Carbon $from, Carbon $to): array
    {
        $period = $from->toDateString().' — '.$to->toDateString();
        $now = now()->format('Y-m-d H:i');
        $card = fn (string $key, array $values, ?string $updated = null) => [
            'values' => $values,
            'definition' => __('sanabel.ambassador_kpis.definitions.'.$key),
            'period' => $period,
            'updated_at' => $updated ?? $now,
        ];

        $tagged = $this->taggedMoney($from, $to);
        $activity = $this->activity($to);

        $registered = Ambassador::query()->where('created_at', '<=', $to)->count();
        $activated = Ambassador::query()->whereNotNull('first_link_opened_at')->where('first_link_opened_at', '<=', $to)->count();
        $producing = AmbassadorPoint::query()->where('source', AmbassadorPoint::FINANCIAL)->where('points', '>', 0)
            ->where('created_at', '<=', $to)->distinct()->count('ambassador_id');

        $byAmbassador = $tagged->groupBy('ambassador_id')->map(fn ($rows) => (int) $rows->sum('held'))->sortDesc();
        $net = (int) $byAmbassador->sum();

        $byMonth = $tagged->groupBy(fn ($r) => $r->ambassador_id.'|'.$r->donor_id)
            ->map(fn ($rows) => $rows->map(fn ($r) => AmbassadorPoints::local(Carbon::parse($r->verified_at))->format('Y-m'))->unique()->count());

        $newDonors = AmbassadorPoint::query()->where('source', AmbassadorPoint::NEW)
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('donor_id')->havingRaw('SUM(points) > 0')->pluck('donor_id')->count();

        $points = AmbassadorPoint::query()
            ->selectRaw("SUM(CASE WHEN status = 'pending' THEN points ELSE 0 END) AS pending")
            ->selectRaw("SUM(CASE WHEN status = 'approved' THEN points ELSE 0 END) AS approved")
            ->selectRaw('SUM(CASE WHEN points < 0 THEN 0 - points ELSE 0 END) AS cancelled')
            ->first();

        $levels = AmbassadorPoint::query()->where('status', AmbassadorPoint::APPROVED)
            ->groupBy('ambassador_id')->selectRaw('ambassador_id, SUM(points) AS total')->pluck('total')
            ->map(fn ($total) => AmbassadorPoints::levelFor((int) $total) ?? 'none')
            ->countBy()->all();

        $reconciliation = (array) Setting::value('ambassador_reconciliation_last', []);

        return [
            'activity' => $card('activity', $activity),
            'funnel' => $card('funnel', ['registered' => $registered, 'activated' => $activated, 'producing' => $producing]),
            'donors' => $card('donors', [
                'new' => $newDonors,
                'returning' => $byMonth->filter(fn (int $months) => $months >= 2)->count(),
                'unique' => $tagged->pluck('donor_id')->unique()->count(),
            ]),
            'net' => $card('net', $tagged->groupBy('currency')->map(fn ($rows) => (int) $rows->sum('held'))->all()),
            'conversion' => $card('conversion', [
                'conversion' => $activated > 0 ? round(100 * $producing / $activated, 1) : null,
                'concentration' => $net > 0 ? round(100 * $byAmbassador->take(5)->sum() / $net, 1) : null,
                'path_cost' => null,
            ]),
            'points' => $card('points', [
                'pending' => (int) ($points->pending ?? 0),
                'approved' => (int) ($points->approved ?? 0),
                'cancelled' => (int) ($points->cancelled ?? 0),
                'levels' => $levels,
                'closed_years' => AmbassadorAnnualResult::query()->distinct()->orderBy('year')->pluck('year')->all(),
            ]),
            'reconciliation' => $card('reconciliation', [
                'donors' => $reconciliation['donors'] ?? null,
                'rows' => $reconciliation['rows'] ?? null,
                'corrections_open' => AmbassadorPointCorrection::query()->whereIn('status', ['requested', 'verified'])->count(),
            ], $reconciliation['at'] ?? '—'),
            'objections' => $card('objections', [
                'open' => Complaint::query()->where('category', Complaint::AMBASSADOR_POINTS_CATEGORY)
                    ->whereIn('status', Complaint::OPEN_STATUSES)->count(),
                'held' => Ambassador::query()->whereNotNull('points_held_at')->count(),
            ]),
        ];
    }

    /**
     * V4.1 §03: «نشط خلال 30 يومًا، مستمر ثلاثة أشهر متتالية، غير نشط بعد 60
     * يومًا». Activity is a link opened or a tagged donation confirmed.
     */
    public function activity(Carbon $at): array
    {
        $lastDonation = DonationAssignment::query()
            ->join('donations', 'donations.id', '=', 'donation_assignments.donation_id')
            ->where('donation_assignments.kind', DonationAssignment::AMBASSADOR)
            ->where('donations.status', 'verified')
            ->where('donations.verified_at', '<=', $at)
            ->groupBy('donation_assignments.subject_id')
            ->selectRaw('donation_assignments.subject_id AS ambassador_id, MAX(donations.verified_at) AS last_at')
            ->pluck('last_at', 'ambassador_id');

        $months = DonationAssignment::query()
            ->join('donations', 'donations.id', '=', 'donation_assignments.donation_id')
            ->where('donation_assignments.kind', DonationAssignment::AMBASSADOR)
            ->where('donations.status', 'verified')
            ->where('donations.verified_at', '>', AmbassadorPoints::local($at)->startOfMonth()->subMonths(2))
            ->where('donations.verified_at', '<=', $at)
            ->get(['donation_assignments.subject_id', 'donations.verified_at'])
            ->groupBy('subject_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => AmbassadorPoints::local(Carbon::parse($r->verified_at))->format('Y-m'))->unique()->count());

        $active = $continuing = $stopped = 0;

        foreach (Ambassador::query()->where('status', Ambassador::ACTIVE)->get(['id', 'last_link_opened_at', 'first_link_opened_at']) as $ambassador) {
            $last = collect([$ambassador->last_link_opened_at, isset($lastDonation[$ambassador->id]) ? Carbon::parse($lastDonation[$ambassador->id]) : null])
                ->filter()->max();

            if ($last !== null && $last->greaterThanOrEqualTo($at->copy()->subDays(30))) {
                $active++;
            }

            if (($months[$ambassador->id] ?? 0) >= 3) {
                $continuing++;
            }

            if ($ambassador->first_link_opened_at !== null && ($last === null || $last->lessThan($at->copy()->subDays(60)))) {
                $stopped++;
            }
        }

        return ['active' => $active, 'continuing' => $continuing, 'stopped' => $stopped];
    }

    /** The tagged confirmed money of the period, net, one row per donation. */
    private function taggedMoney(Carbon $from, Carbon $to): Collection
    {
        return DonationAssignment::query()
            ->join('donations', 'donations.id', '=', 'donation_assignments.donation_id')
            ->where('donation_assignments.kind', DonationAssignment::AMBASSADOR)
            ->whereIn('donations.status', ['verified', 'reversed'])
            ->whereNull('donations.reversal_of_id')
            ->whereNull('donations.deleted_at')
            ->whereBetween('donations.verified_at', [$from, $to])
            ->select(['donation_assignments.subject_id AS ambassador_id', 'donations.donor_id', 'donations.currency', 'donations.verified_at'])
            ->addSelect(DB::raw('('.Donation::heldAmount()->getValue(DB::connection()->getQueryGrammar()).') AS held'))
            ->get();
    }
}
