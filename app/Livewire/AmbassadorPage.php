<?php

namespace App\Livewire;

use App\Models\AmbassadorPoint;
use App\Models\Campaign;
use App\Models\Complaint;
use App\Models\MediaKitItem;
use App\Models\Setting;
use App\Services\AmbassadorPoints;
use App\Services\ComplaintEscalation;
use App\Services\ComplaintService;
use App\Services\QrCode;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Livewire\Component;

/**
 * T-365 — the ambassador's own page: their link, its code, and what it brought.
 *
 * And never a payment. Our reading fixed this as a display rule before any of
 * it was built, because it is the rule an ambassador's page is most likely to
 * break by accident: «لا تفاصيل دفع فردية للسفير اطلاقا». An ambassador is
 * told how many people gave through their link. Who they are, what each gave
 * and when are not theirs, and no screen of theirs may add them up into a
 * sentence that says it anyway — which is why the small numbers below are
 * withheld rather than shown exactly.
 *
 * T-486 — stage two, interface أ of V4.1: «المتبرعون الفريدون · العطاء المؤكد ·
 * السنابل · النقاط المؤكدة · المستوى الحالي · الهدف — بقي … نقطة · المكتبة
 * الإعلامية · شارك الخير · الدعم والاعتراضات · روابطي • سجل النقاط • ملخص
 * شهري». The points are shown pending, approved and cancelled apart (answer
 * 2), the log and the summary are by month and source and never by donor, and
 * a campaign's figures are withheld below three donors and merged into the
 * total.
 */
class AmbassadorPage extends Component
{
    /**
     * Below this, a count is one or two people, and «two donors gave» is a
     * sentence about what one of them gave. Our reading named three, and the
     * association's own document asked for it.
     */
    public const FEWEST_SHOWN = 3;

    /** T-486 — the objection form. */
    public string $objectionMonth = '';

    public string $objectionBody = '';

    public ?string $notice = null;

    public static function objectionDays(): int
    {
        return (int) Setting::value('ambassador_objection_days', config('sanabel.setting_defaults.ambassador_objection_days', 30));
    }

    /**
     * Whether a month may still be objected to: from its first day to thirty
     * days after its last, on the Damascus calendar.
     */
    public static function mayObjectTo(string $month): bool
    {
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            return false;
        }

        $start = Carbon::createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00', AmbassadorPoints::TZ);
        $deadline = $start->copy()->endOfMonth()->addDays(self::objectionDays());

        return ! now()->lessThan($start) && ! now()->greaterThan($deadline);
    }

    /** «الاعتراض خلال 30 يومًا، رد مستهدف 10 أيام عمل» (§14). */
    public function object(): void
    {
        $this->notice = null;
        $ambassador = auth()->user()?->ambassador;
        abort_unless($ambassador !== null, 404);

        $this->validate([
            'objectionMonth' => ['required', 'string'],
            'objectionBody' => ['required', 'string', 'min:10', 'max:2000'],
        ], attributes: [
            'objectionMonth' => __('sanabel.ambassador_points.objection_month'),
            'objectionBody' => __('sanabel.ambassador_points.objection_body'),
        ]);

        if (preg_match('/^\d{4}-\d{2}$/', $this->objectionMonth) !== 1) {
            $this->addError('objectionMonth', __('sanabel.ambassador_points.objection_bad_month'));

            return;
        }

        if (! self::mayObjectTo($this->objectionMonth)) {
            $this->addError('objectionMonth', __('sanabel.ambassador_points.objection_late', ['days' => self::objectionDays()]));

            return;
        }

        $complaint = app(ComplaintService::class)->file([
            'subject_ar' => __('sanabel.ambassador_points.objection_subject', ['month' => $this->objectionMonth]),
            'body_ar' => $this->objectionBody,
            'category' => Complaint::AMBASSADOR_POINTS_CATEGORY,
            // T-499 — about the points, not a person: «لا أحد محدد».
            'against_office' => 'none',
        ], null, auth()->user());

        $this->objectionBody = '';
        $this->notice = __('sanabel.ambassador_points.objection_sent', ['ref' => $complaint->reference_no]);
    }

    /** §12 «النشر بموافقة منفصلة» — the ambassador's own switch. */
    public function toggleRecognition(): void
    {
        $ambassador = auth()->user()?->ambassador;
        abort_unless($ambassador !== null, 404);

        $ambassador->update(['recognition_consent_at' => $ambassador->recognition_consent_at ? null : now()]);
    }

    public function render()
    {
        $ambassador = auth()->user()?->ambassador;

        abort_unless($ambassador !== null, 404);

        $points = app(AmbassadorPoints::class);
        $brought = $points->broughtBy($ambassador);
        $donors = $brought->pluck('donor_id')->unique()->count();
        $shown = $donors >= self::FEWEST_SHOWN;

        /*
         | «تحجب تفاصيل الحملة المالية عند أقل من ثلاثة متبرعين وتدمج في
         | الإجمالي». A campaign's line appears only once three different
         | donors gave to it; below that its money is inside the total and
         | nowhere else.
         */
        $campaigns = $shown
            ? $brought->whereNotNull('campaign_id')->groupBy('campaign_id')
                ->filter(fn ($rows) => $rows->pluck('donor_id')->unique()->count() >= self::FEWEST_SHOWN)
                ->map(fn ($rows, $id) => [
                    'title' => Campaign::withTrashed()->find($id)?->title_ar,
                    'total' => (int) $rows->sum('held'),
                ])->values()
            : collect();

        $ledger = AmbassadorPoint::query()->where('ambassador_id', $ambassador->getKey())->get();

        /*
         | By the period the points are for, and by source, never by donor —
         | a refund in April of March's money is March's (§14). A year's reach
         | is its year; a new-donor bonus is the month of its first gift, not
         | the day. A month's financial line is a figure about what the people
         | behind it gave, so below three donors it is withheld like «العطاء
         | المؤكد» and stays inside the totals above.
         */
        $log = $ledger
            ->groupBy(fn (AmbassadorPoint $p) => substr((string) $p->period, 0, 7).'|'.$p->source)
            ->map(function ($rows, $key) {
                [$month, $source] = explode('|', $key);

                return [
                    'month' => $month,
                    'source' => $source,
                    'pending' => (int) $rows->where('status', AmbassadorPoint::PENDING)->sum('points'),
                    'approved' => (int) $rows->where('status', AmbassadorPoint::APPROVED)->sum('points'),
                    'cancelled' => -1 * (int) $rows->where('points', '<', 0)->sum('points'),
                    'donors' => $rows->pluck('donor_id')->unique()->count(),
                ];
            });

        $withheld = $log->contains(fn ($row) => $row['source'] === AmbassadorPoint::FINANCIAL && $row['donors'] < self::FEWEST_SHOWN);

        $log = $log
            ->reject(fn ($row) => $row['source'] === AmbassadorPoint::FINANCIAL && $row['donors'] < self::FEWEST_SHOWN)
            ->map(fn ($row) => Arr::except($row, 'donors'))
            ->sortByDesc(fn ($row) => $row['month'].'|'.$row['source'])
            ->values();

        $monthly = $log->groupBy('month')->map(fn ($rows, $month) => [
            'month' => $month,
            'pending' => $rows->sum('pending'),
            'approved' => $rows->sum('approved'),
            'cancelled' => $rows->sum('cancelled'),
        ])->values();

        // The months still open to an objection: this one and the last ones
        // whose thirty days have not run out.
        $months = collect(range(0, 2))
            ->map(fn (int $back) => AmbassadorPoints::local(now())->startOfMonth()->subMonthsNoOverflow($back)->format('Y-m'))
            ->filter(fn (string $month) => self::mayObjectTo($month))
            ->values();

        $link = route('ambassador.link', ['code' => $ambassador->code]);

        return view('livewire.ambassador-page', [
            'ambassador' => $ambassador,
            'link' => $link,
            'qrSvg' => app(QrCode::class)->svg($link, moduleSize: 4, quietZone: 2),
            'donors' => $shown ? $donors : null,
            'giving' => $shown ? (int) $brought->sum('held') : null,
            'campaigns' => $campaigns,
            'fewest' => self::FEWEST_SHOWN,
            /*
             | Withheld and empty are not the same thing, and the page used to
             | say the first when it meant the second: a new ambassador who
             | had reached nobody read a rule about privacy as though figures
             | were being kept from them. The same answer T-265 gives every
             | empty list on this site.
             */
            'anyYet' => $ambassador->assignments()->exists() || $brought->isNotEmpty(),
            'summary' => $points->summary($ambassador),
            'sunbulaPoints' => AmbassadorPoints::sunbulaPoints(),
            'log' => $log,
            'monthly' => $monthly,
            'financialWithheld' => $withheld,
            'months' => $months,
            'objectionDays' => self::objectionDays(),
            'workingDays' => ComplaintEscalation::dueWorkingDays(null, Complaint::AMBASSADOR_POINTS_CATEGORY),
            'objections' => Complaint::query()
                ->where('submitted_by', auth()->id())
                ->where('category', Complaint::AMBASSADOR_POINTS_CATEGORY)
                ->latest('id')->take(20)->get(['reference_no', 'subject_ar', 'status', 'created_at']),
            /*
             | T-373 — «المكتبة الاعلامية». The association writes the post
             | once and every ambassador shares the same words; without it
             | each of them writes their own about a family they have never
             | met, and the association learns what was said afterwards.
             */
            'kit' => MediaKitItem::published()->get(),
        ])->layout('layouts.app');
    }
}
