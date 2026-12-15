<?php

namespace App\Filament\Pages;

use App\Models\Campaign;
use App\Models\DistributionItem;
use App\Models\Fund;
use App\Models\Referral;
use App\Models\Region;
use App\Models\Scopes\RegionScope;
use App\Models\Setting;
use App\Services\AuditTrail;
use App\Services\ImpactIndicators;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * T-436 — item 24: an impact report for large donors and partner bodies.
 *
 * The association approved our recommendation as written: a printed report
 * with aggregate numbers only, and no login for the reader it is printed
 * for. So this is a page in the association's own panel that a few roles
 * open, filter, and print with the browser.
 *
 * Aggregates only, and small ones hidden: a count from 1 to the threshold
 * less one (setting `impact_report_min_cell`, default 5) is printed as
 * «أقل من 5», and an amount whose families are hidden is hidden with them.
 * getReport() hands the view cells that are already suppressed, so a raw
 * small count never leaves this class.
 *
 * T-475 — «يتم توحيد تعريف المؤشرات ومصدر البيانات بين شريط الأرقام وتقرير
 * الأثر، مع المحافظة على خصوصية المستفيدين، دون إخفاء الأرقام الإجمالية
 * العامة», 15 December. The figures the front page's strip also shows are
 * asked of ImpactIndicators, the strip's own source, and printed under the
 * strip's own words (SHARED). And the threshold now hides a cell of a
 * breakdown only — a region, a fund or a campaign: the report over the
 * whole association prints every figure as it is, however small.
 *
 * Opening and filtering write nothing to the log (T-291, T-360: logging
 * every read buries the ones that matter). Printing does: the print button
 * writes `exported`, as AuditTrail says a print view should.
 */
class ImpactReport extends Page implements HasForms
{
    use InteractsWithForms;

    /**
     * T-475 — the cells that are the strip's own figures: cell => the key
     * of PlatformStats::all() (and of its label, `sanabel.public.stat_*`).
     */
    public const SHARED = [
        'families_helped' => 'beneficiaries',
        'support_amount' => 'disbursed',
        'campaigns_completed' => 'campaigns_completed',
        'collected' => 'donated',
        'donations' => 'donations',
    ];

    protected static ?string $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?string $slug = 'impact-report';

    protected static string $view = 'filament.pages.impact-report';

    public ?array $filters = [];

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.impact.nav');
    }

    public function getTitle(): string
    {
        return __('sanabel.impact.title');
    }

    /**
     * The key, and the association's whole view. The report counts the
     * association, not a place: an account limited to a region is refused
     * even if a matrix edit hands it the key.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) $user?->can_('view_impact_report') && ! RegionScope::limits($user);
    }

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
        ]);
    }

    public function form(Forms\Form $form): Forms\Form
    {
        return $form
            ->statePath('filters')
            ->columns(5)
            ->schema([
                Forms\Components\DatePicker::make('from')
                    ->label(__('sanabel.impact.from'))
                    ->required()
                    ->live(),
                Forms\Components\DatePicker::make('to')
                    ->label(__('sanabel.impact.to'))
                    ->required()
                    ->afterOrEqual('from')
                    ->live(),
                // The title only, and only of a campaign that was published:
                // a draft's title is not public and is not printed.
                Forms\Components\Select::make('campaign_id')
                    ->label(__('sanabel.impact.campaign'))
                    ->placeholder(__('sanabel.impact.any'))
                    ->options(fn () => Campaign::query()->where('is_published', true)->orderByDesc('id')->pluck('title_ar', 'id')->all())
                    ->searchable()
                    ->live(),
                Forms\Components\Select::make('fund_id')
                    ->label(__('sanabel.impact.fund'))
                    ->placeholder(__('sanabel.impact.any'))
                    ->options(fn () => Fund::query()->orderBy('id')->pluck('name_ar', 'id')->all())
                    ->live(),
                Forms\Components\Select::make('region_id')
                    ->label(__('sanabel.impact.region'))
                    ->placeholder(__('sanabel.impact.any'))
                    ->options(fn () => Region::query()->orderBy('name_ar')->pluck('name_ar', 'id')->all())
                    ->searchable()
                    ->live(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label(__('sanabel.impact.print'))
                ->icon('heroicon-o-printer')
                ->disabled(fn () => $this->period() === null)
                ->action(function () {
                    abort_unless(static::canAccess(), 403);

                    if (! $period = $this->period()) {
                        return;
                    }

                    // Which report and which filters, never a figure in it.
                    AuditTrail::exported(self::class, auth()->user(), array_filter([
                        'source' => 'impact_report',
                        'format' => 'print',
                        'from' => $period[0]->toDateString(),
                        'to' => $period[1]->toDateString(),
                        'campaign_id' => $this->filterId('campaign_id'),
                        'fund_id' => $this->filterId('fund_id'),
                        'region_id' => $this->filterId('region_id'),
                    ]));

                    $this->js('window.print()');
                }),
        ];
    }

    /** The threshold under which a count is not printed. Never below one. */
    public function minCell(): int
    {
        return max(1, (int) Setting::value(
            'impact_report_min_cell',
            config('sanabel.setting_defaults.impact_report_min_cell'),
        ));
    }

    /** @return array{0:Carbon,1:Carbon}|null null when the period is not a period. */
    public function period(): ?array
    {
        $from = $this->filters['from'] ?? null;
        $to = $this->filters['to'] ?? null;

        if (! $from || ! $to) {
            return null;
        }

        try {
            $from = Carbon::parse($from)->startOfDay();
            $to = Carbon::parse($to)->endOfDay();
        } catch (\Throwable) {
            return null;
        }

        return $from->lte($to) ? [$from, $to] : null;
    }

    private function filterId(string $key): ?int
    {
        $value = $this->filters[$key] ?? null;

        return $value === null || $value === '' ? null : (int) $value;
    }

    /** The names of the chosen filters, for the printed heading. @return array<string,string> */
    public function filterNames(): array
    {
        return array_filter([
            'campaign' => ($id = $this->filterId('campaign_id')) ? Campaign::withTrashed()->where('is_published', true)->whereKey($id)->value('title_ar') : null,
            'fund' => ($id = $this->filterId('fund_id')) ? Fund::whereKey($id)->value('name_ar') : null,
            'region' => ($id = $this->filterId('region_id')) ? Region::whereKey($id)->value('name_ar') : null,
        ]);
    }

    /**
     * Every cell is ['value' => int|null, 'state' => shown|suppressed|na].
     *
     * @return array<string,array{value:int|null,state:string}>|null
     */
    public function getReport(): ?array
    {
        if (! $period = $this->period()) {
            return null;
        }

        [$from, $to] = $period;

        $fundId = $this->filterId('fund_id');
        $campaignId = $this->filterId('campaign_id');
        $regionId = $this->filterId('region_id');
        $regionIds = $regionId ? Region::descendantIds($regionId) : null;

        // Distributions and health cards carry no fund and no campaign; under
        // either filter they do not apply rather than read as nought.
        $narrowed = $fundId !== null || $campaignId !== null;

        /*
         | T-475 — «دون إخفاء الأرقام الإجمالية العامة». A cell is hidden only
         | in a breakdown, where a small count can point at a household (a
         | village) or at one gift (a fund, a campaign). With no filter every
         | figure is the association's whole, and is printed as it is.
         */
        $min = $narrowed || $regionIds !== null ? $this->minCell() : 1;

        $indicators = app(ImpactIndicators::class);

        /*
         | T-475 — «الأسر المستفيدة» is the strip's: families an executed
         | payment reached. A family reached only by a distribution or a
         | health card is counted on its own line below, not here.
         */
        $support = $indicators->assistanceDisbursed($period, $fundId, $campaignId, $regionIds);

        $cells = [];
        $cells['families_helped'] = $this->count($support['families'], $min);
        $cells['support_amount'] = $this->measure($support['amount'], $cells['families_helped']);

        if ($narrowed) {
            foreach (['distributions_families', 'distributions_amount', 'referrals_families', 'referrals_used'] as $key) {
                $cells[$key] = self::na();
            }
        } else {
            $distributions = $this->distributions($from, $to, $regionIds);
            $cells['distributions_families'] = $this->count($distributions['families'], $min);
            $cells['distributions_amount'] = $this->measure($distributions['amount'], $cells['distributions_families']);

            $referrals = $this->referrals($from, $to, $regionIds);
            $cells['referrals_families'] = $this->count($referrals['families'], $min);
            $cells['referrals_used'] = $this->measure($referrals['used'], $cells['referrals_families'], $min);
        }

        $cells['campaigns_completed'] = $this->count(
            $indicators->campaignsCompleted($period, $fundId, $campaignId, $regionIds),
            $min,
        );

        // Donations carry no place, so a region has nothing to say about them.
        if ($regionIds !== null) {
            $cells['collected'] = self::na();
            $cells['donations'] = self::na();
        } else {
            /*
             | T-449 — a total behind fewer donations than the threshold is
             | a donor's own gift, or near enough: hidden like a family's.
             */
            $collected = $indicators->donationsReceived($period, $fundId, $campaignId);
            $cells['donations'] = $this->count($collected['donations'], $min);
            $cells['collected'] = $this->measure($collected['amount'], $cells['donations']);
        }

        return $cells;
    }

    /**
     * T-449 — dated by its own `executed_at`, set once when it is handed
     * over. Its `updated_at` moved whenever a merge or an anonymisation
     * touched the row, and carried a past distribution into that month.
     *
     * @return array{amount:int,families:int}
     */
    private function distributions(Carbon $from, Carbon $to, ?array $regionIds): array
    {
        $query = DistributionItem::query()
            ->where('status', 'executed')
            ->whereBetween('executed_at', [$from, $to])
            ->when($regionIds, fn (Builder $q) => $q->whereIn('beneficiary_id', ImpactIndicators::familiesIn($regionIds)));

        return [
            'amount' => (int) (clone $query)->sum('amount'),
            'families' => (clone $query)->distinct()->count('beneficiary_id'),
        ];
    }

    /**
     * A health card carries no amount: the provider is paid outside it.
     *
     * @return array{used:int,families:int}
     */
    private function referrals(Carbon $from, Carbon $to, ?array $regionIds): array
    {
        $query = Referral::query()
            ->where('status', 'used')
            ->whereBetween('used_at', [$from, $to])
            ->when($regionIds, fn (Builder $q) => $q->whereIn('beneficiary_id', ImpactIndicators::familiesIn($regionIds)));

        return [
            'used' => (clone $query)->count(),
            'families' => (clone $query)->distinct()->count('beneficiary_id'),
        ];
    }

    /**
     * A count: nought is printed as nought, so a true zero stays distinct
     * from a hidden figure; from one to the threshold less one it is hidden.
     */
    private function count(int $count, int $min): array
    {
        return $count > 0 && $count < $min
            ? ['value' => null, 'state' => 'suppressed']
            : self::shown($count);
    }

    /**
     * A figure that belongs to a count of families: hidden whenever they
     * are. A count of things (health cards) is also hidden on its own.
     */
    private function measure(int $value, array $families, ?int $min = null): array
    {
        if ($families['state'] === 'suppressed') {
            return ['value' => null, 'state' => 'suppressed'];
        }

        return $min === null ? self::shown($value) : $this->count($value, $min);
    }

    private static function shown(int $value): array
    {
        return ['value' => $value, 'state' => 'shown'];
    }

    private static function na(): array
    {
        return ['value' => null, 'state' => 'na'];
    }
}
