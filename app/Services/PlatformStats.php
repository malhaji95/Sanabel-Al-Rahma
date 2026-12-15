<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Region;
use Illuminate\Support\Facades\Cache;

/**
 * The figures the front page counts, and nothing that identifies a family.
 *
 * T-87 — it used to load every published family with its assessments to count
 * how many were covered, which is the homepage carrying the whole table on
 * every visit. It asks for the needs alone and counts what is still short: a
 * family with no approved assessment has no need and is covered, which is why
 * the covered figure is the total less the short rather than a filter over
 * models.
 *
 * T-183 — «نعم نريده أن يتحرك أمام العين بدون تحميل», 29 October. The strip
 * is a Livewire component now and asks again every few seconds, so the same
 * few queries would be run once per visitor per poll. The answer is cached
 * for a shorter time than the poll: every visitor sees a figure at most a
 * breath old, and the database answers once for all of them.
 *
 * T-475 — «يتم توحيد تعريف المؤشرات ومصدر البيانات بين شريط الأرقام وتقرير
 * الأثر», 15 December. Every figure the impact report also prints — money in,
 * money out, the families it reached, the campaigns completed — is asked of
 * ImpactIndicators, with no period, and is the report's own figure over
 * every day there has been. What stays here is what only the strip shows:
 * the state of today (families published, covered, in each band; campaigns
 * published).
 */
class PlatformStats
{
    /** Shorter than the poll, so a poll finds a fresh answer rather than its own. */
    private const SECONDS = 10;

    public function __construct(
        private readonly RankingService $ranking,
        private readonly CoverageService $coverage,
        private readonly ImpactIndicators $indicators,
    ) {}

    /** @return array<string,mixed> */
    public function all(): array
    {
        // T-449 — v2: the shape T-441 gave the answer. A key the old shape
        // was cached under is never read back as the new one after a deploy.
        return Cache::remember('platform.stats.v2', self::SECONDS, fn () => $this->compute());
    }

    /** @return array<string,mixed> */
    private function compute(): array
    {
        $needs = $this->ranking->publishedNeeds();
        $funded = $this->coverage->fundedForMonthByNeed($needs);

        $families = Beneficiary::published()->count();

        // T-89 — the five figures the design asks for, over the needs alone.
        $bands = ['critical' => 0, 'middle' => 0, 'low' => 0, 'complete' => 0];

        foreach ($needs as $id => $need) {
            $bands[$this->coverage->bandOf($need, $funded[$id] ?? 0)]++;
        }

        $bands['complete'] += $families - count($needs);

        /*
         | T-99 — the two money figures the association asked for on 15
         | October, read from verified rows only (T-183: «المبالغ لا تظهر إلا
         | بعد تأكيد أمين الصندوق»), less what was given back (T-389, T-449);
         | T-441 — «إجمالي المساعدات المصروفة» و«الأسر المستفيدة»، what
         | actually went out. T-475 — each defined once, in ImpactIndicators.
         */
        $received = $this->indicators->donationsReceived();
        $disbursed = $this->indicators->assistanceDisbursed();

        return [
            'families' => $families,
            'regions' => Region::where('is_active', true)->where('type', '!=', 'governorate')->count(),
            'covered' => $bands['complete'],
            'bands' => $bands,
            // What the «الدفع المباشر» card counts: families a donor could
            // give to right now.
            'open' => $families - $bands['complete'],
            'donated' => $received['amount'],
            // «عداد التبرع المباشر»: how many transfers arrived and were
            // matched. A count beside the sum, so the page says both «how
            // much» and «from how many hands».
            'donations' => $received['donations'],
            'disbursed' => $disbursed['amount'],
            'beneficiaries' => $disbursed['families'],
            // T-441 — «فزعة»: the published ones, in every state. And
            // «فزعات مكتملة» (T-475) what the impact report counts: the
            // published ones executed and closed.
            'campaigns' => Campaign::where('is_published', true)->count(),
            'campaigns_completed' => $this->indicators->campaignsCompleted(),
        ];
    }
}
