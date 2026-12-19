<?php

namespace App\Filament\Pages;

use App\Models\Basket;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Disbursement;
use App\Models\DistributionItem;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Sponsorship;
use App\Models\SponsorshipInstallment;
use App\Services\CoverageService;
use App\Services\PermissionService;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The operational reports the association listed: what was collected, what
 * was earmarked, what went out, what is still held or waiting, the
 * sponsorships, what failed, how the families are covered, and the
 * campaigns.
 *
 * Figures for one month, read from the same tables the screens read. Nothing
 * here is an analysis; it is the count, so the association stops exporting a
 * list to arrive at a number it already owns.
 */
class OperationalReports extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static string $view = 'filament.pages.operational-reports';

    public ?string $month = null;

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public function getTitle(): string
    {
        return __('sanabel.reports.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.reports.title');
    }

    /**
     * These are the association's figures, not a user's own. Almost every
     * role holds `view_reports`, but a donor's and a provider's is scoped to
     * their own work, so the scope is what decides here rather than the key.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user?->can_('view_reports')) {
            return false;
        }

        return in_array(
            app(PermissionService::class)->scopeFor($user, 'view_reports'),
            ['all', 'area'],
            true,
        );
    }

    /**
     * T-134 — «بالنسبة لمشرف المنطقة عند KPI Cards ضمن لوحة التحكم يجب ان
     * تظهر له فقط البيانات التي تخصه … مشرف المنطقة ما الشكاوي التي تظهر عنده
     * والتقارير التشغيلية حتى المندوب كذلك؟», 28 October.
     *
     * The page opened for an area scope as well as for the association's own
     * accounts, and five of its six blocks have no region in them at all: a
     * donation, a basket, a sponsorship, a campaign and a disbursement belong
     * to the association, not to a place. So an area supervisor opened the
     * operational reports and read the association's whole cash position —
     * what was collected this month, what is still held, what was reversed.
     *
     * The family block is the one that is already narrowed, because every
     * query in it reads `beneficiaries` through the region scope. That block
     * is the area supervisor's report; the rest is the association's.
     */
    public function seesMoney(): bool
    {
        return app(PermissionService::class)->scopeFor(auth()->user(), 'view_reports') === 'all';
    }

    /** The blocks this reader may see, in the order the screen draws them. */
    public function sections(): array
    {
        return $this->seesMoney()
            ? ['money', 'families', 'sponsorships', 'failures', 'campaigns']
            : ['families'];
    }

    public function mount(): void
    {
        $this->month = now()->startOfMonth()->toDateString();
        $this->form->fill(['month' => $this->month]);
    }

    public function form(Forms\Form $form): Forms\Form
    {
        return $form->schema([
            Forms\Components\Select::make('month')
                ->label(__('sanabel.reports.month'))
                ->options($this->monthOptions())
                ->live()
                ->afterStateUpdated(fn ($state) => $this->month = $state),
        ]);
    }

    /** @return array<string,string> the last twelve months, newest first. */
    private function monthOptions(): array
    {
        return collect(range(0, 11))
            ->mapWithKeys(function (int $back) {
                $month = now()->startOfMonth()->subMonthsNoOverflow($back);

                return [$month->toDateString() => $month->translatedFormat('F Y')];
            })
            ->all();
    }

    private function from(): Carbon
    {
        return Carbon::parse($this->month ?? now()->startOfMonth())->startOfMonth();
    }

    /** @return array<string,array<string,int|string>> */
    public function getReport(): array
    {
        $from = $this->from();
        $to = $from->copy()->endOfMonth();

        // Computed only where it is shown: a figure an account may not read
        // is not worth the queries, and a report that counts what it hides is
        // one edit away from printing it.
        return array_filter([
            'money' => $this->seesMoney() ? $this->money($from, $to) : null,
            'sponsorships' => $this->seesMoney() ? $this->sponsorships() : null,
            'failures' => $this->seesMoney() ? $this->failures($from, $to) : null,
            'families' => $this->families(),
            'campaigns' => $this->seesMoney() ? $this->campaigns() : null,
        ]);
    }

    private function money(Carbon $from, Carbon $to): array
    {
        $verified = fn (?string $designation = null) => (int) Donation::query()
            ->where('status', 'verified')
            ->whereNull('reversal_of_id')
            ->whereBetween('verified_at', [$from, $to])
            ->when($designation, fn ($q) => $q->where('designation', $designation))
            // T-449 — less what a partial refund gave back, in the month of
            // the original, as a full reversal drops the original from it.
            ->sum(Donation::heldAmount());

        /*
         | T-498 — what donors added on top of their donations, each a figure
         | of its own and outside «المحصَّل», which stays the donations alone.
         | Read as `collected` is: verified rows of the month that are not
         | themselves reversals, a full reversal having already taken its
         | original out of `verified`, less what any reversal row against
         | them gave back of the same extra.
         */
        $extra = fn (string $column) => (int) Donation::query()
            ->where('status', 'verified')
            ->whereNull('reversal_of_id')
            ->whereBetween('verified_at', [$from, $to])
            ->sum(DB::raw("donations.{$column} - COALESCE((SELECT SUM(r.{$column}) FROM donations r"
                .' WHERE r.reversal_of_id = donations.id AND r.deleted_at IS NULL), 0)'));

        return [
            'collected' => $verified(),
            'earmarked' => $verified('earmarked'),
            'general' => $verified('general'),
            // What the association actually tied to named families this month.
            'allocated' => (int) DonationAllocation::query()
                ->join('donations', 'donations.id', '=', 'donation_allocations.donation_id')
                ->where('donations.status', 'verified')
                ->whereNull('donations.reversal_of_id')
                ->whereNull('donations.deleted_at')
                ->whereBetween('donations.verified_at', [$from, $to])
                ->sum('donation_allocations.amount'),
            /*
             | What left through an approved disbursement order.
             |
             | T-474 — «تظهر الدفعات التي تم تحويلها فعلياً ضمن التقارير
             | المالية، مع تمييزها بأنها محل اعتراض», 15 December. A transfer
             | the family disputes did leave the fund, so it is in this
             | figure, and the line under it says how much of it is disputed.
             | It stays out of every figure of help that reached a family.
             */
            'disbursed' => (int) Disbursement::query()
                ->whereIn('status', Disbursement::TRANSFERRED)
                ->whereBetween('executed_at', [$from, $to])
                ->sum('amount'),
            'disbursed_disputed' => (int) Disbursement::query()
                ->where('status', 'disputed')
                ->whereBetween('executed_at', [$from, $to])
                ->sum('amount'),
            'pending' => (int) Donation::where('status', 'pending')->sum('amount'),
            // T-412 — the same «held» the donor's pages read, including a
            // basket whose transfer is waiting for the treasurer.
            'reserved' => (int) Basket::query()->holding()
                ->withSum('items', 'amount')
                ->get()
                ->sum('items_sum_amount'),
            'reversed' => (int) Donation::query()
                ->whereNotNull('reversal_of_id')
                ->whereBetween('verified_at', [$from, $to])
                ->sum('amount'),
            'sustain' => $extra('sustain_amount'),
            'fee_cover' => $extra('fee_cover_amount'),
        ];
    }

    private function sponsorships(): array
    {
        return [
            'active' => Sponsorship::where('status', 'active')->count(),
            'lapsed' => Sponsorship::where('status', 'lapsed')->count(),
            'due' => SponsorshipInstallment::where('status', 'due')->count(),
            'overdue' => SponsorshipInstallment::where('status', 'overdue')->count(),
        ];
    }

    private function failures(Carbon $from, Carbon $to): array
    {
        return [
            'distribution_items' => DistributionItem::where('status', 'failed')->count(),
            'disbursements' => Disbursement::where('status', 'failed')->count(),
            'disputed' => Disbursement::where('status', 'disputed')->count(),
            // Still waiting on a household past its window: followed up, not
            // closed, and never counted as an objection they did not make.
            'awaiting_overdue' => Disbursement::where('status', 'executed')
                ->whereNotNull('escalated_at')->count(),
            'rejected_donations' => Donation::where('status', 'rejected')
                ->whereBetween('updated_at', [$from, $to])->count(),
        ];
    }

    private function families(): array
    {
        $coverage = app(CoverageService::class);
        $published = Beneficiary::published()->get();
        $funded = $coverage->fundedForMonthForMany($published, $this->from());

        $bands = ['complete' => 0, 'critical' => 0, 'middle' => 0, 'low' => 0];

        foreach ($published as $family) {
            $bands[$coverage->priorityBand($family, $funded[$family->getKey()] ?? 0, $this->from())]++;
        }

        return array_merge($bands, [
            'published' => $published->count(),
            'awaiting_approval' => Beneficiary::where('status', 'pending_approval')->count(),
            'needs_reassessment' => Beneficiary::where('status', 'needs_reassessment')->count(),
        ]);
    }

    private function campaigns(): array
    {
        return [
            'active' => Campaign::where('status', 'active')->count(),
            'funded' => Campaign::where('status', 'funded')->count(),
            'lapsed' => Campaign::where('status', 'lapsed')->count(),
            'goal' => (int) Campaign::whereIn('status', ['active', 'funded'])->sum('goal_amount'),
        ];
    }
}
