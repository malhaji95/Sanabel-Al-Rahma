<?php

use App\Filament\Pages\ImpactReport;
use App\Livewire\PlatformCounters;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Disbursement;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\Setting;
use App\Services\DonationService;
use App\Services\PlatformStats;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 | T-475 — «نعم، يتم توحيد تعريف المؤشرات ومصدر البيانات بين شريط الأرقام
 | وتقرير الأثر، مع المحافظة على خصوصية المستفيدين، دون إخفاء الأرقام
 | الإجمالية العامة», 15 December.
 |
 | The strip on the front page counts since the first day; the impact report
 | over the period it is given. Over a period that holds every day, the two
 | print the same figure — and the report hides a small cell only where it
 | breaks the whole down by place, never the whole itself.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Cache::forget('platform.stats.v2');
});

/** A payment that went out, dated as DisbursementService::execute dates it. */
function oneFigurePaid(Beneficiary $family, int $amount, string $status = 'executed'): void
{
    Disbursement::create([
        'beneficiary_id' => $family->id,
        'amount' => $amount,
        'currency' => 'SYP',
        'period' => now()->startOfMonth(),
        'status' => $status,
        'executed_at' => now(),
    ]);
}

function oneFigureDonation(int $amount, string $status = 'verified'): Donation
{
    return Donation::factory()->create([
        'donor_id' => Donor::factory()->create()->id,
        'amount' => $amount,
        'status' => $status,
        'verified_at' => $status === 'verified' ? now() : null,
    ]);
}

/** The report over every day there has been, with these filters. */
function oneFigureReport(array $filters = []): array
{
    $page = new ImpactReport;
    $page->filters = array_merge([
        'from' => '2020-01-01',
        'to' => now()->toDateString(),
    ], $filters);

    return $page->getReport();
}

it('prints on the strip and in the impact report the same figure for the same data', function () {
    $families = collect(range(1, 2))->map(fn () => publishedCase($this->region));

    oneFigurePaid($families[0], 40_000);
    oneFigurePaid($families[0], 15_000, 'received');
    oneFigurePaid($families[1], 25_000, 'reconciled');
    // Not out, or not as recorded: neither counts it.
    oneFigurePaid($families[1], 900_000, 'approved');
    oneFigurePaid($families[1], 800_000, 'disputed');

    oneFigureDonation(70_000);
    oneFigureDonation(30_000);
    oneFigureDonation(500_000, 'pending');

    $closed = Campaign::factory()->create([
        'is_published' => true,
        'status' => 'awaiting_execution',
        'surplus_policy_text_ar' => 'يُنقل الفائض.',
    ]);
    $closed->update(['status' => 'completed']);
    Campaign::factory()->create([
        'is_published' => true,
        'status' => 'active',
        'surplus_policy_text_ar' => 'يُنقل الفائض.',
    ])->update(['status' => 'funded']);

    $strip = app(PlatformStats::class)->all();
    $report = oneFigureReport();

    expect($strip)->toMatchArray([
        'beneficiaries' => 2,
        'disbursed' => 80_000,
        'campaigns_completed' => 1,
        'donated' => 100_000,
        'donations' => 2,
    ]);

    // Every figure the two share, cell for cell — and shown, though two
    // families and two donations are below the threshold of five.
    foreach (ImpactReport::SHARED as $cell => $figure) {
        expect($report[$cell])->toBe(['value' => $strip[$figure], 'state' => 'shown'], $cell);
    }

    // And on the two pages, under the same words.
    Setting::put('stat_campaigns_completed', true);

    $front = Livewire::test(PlatformCounters::class)->html();
    $printed = Livewire::test(ImpactReport::class)->set('filters.from', '2020-01-01')->html();

    foreach (ImpactReport::SHARED as $figure) {
        foreach ([$front, $printed] as $html) {
            expect($html)->toContain(__('sanabel.public.stat_'.$figure))
                ->toContain(number_format($strip[$figure]));
        }
    }
});

it('leaves a reversed donation out of both, and counts the rest', function () {
    $reversed = oneFigureDonation(100_000);
    oneFigureDonation(30_000);

    app(DonationService::class)->reverse($reversed, userWithRole('admin')->id, 'تحويل مكرر');

    $strip = app(PlatformStats::class)->all();
    $report = oneFigureReport();

    expect($strip['donated'])->toBe(30_000)
        ->and($strip['donations'])->toBe(1)
        ->and($report['collected'])->toBe(['value' => 30_000, 'state' => 'shown'])
        ->and($report['donations'])->toBe(['value' => 1, 'state' => 'shown']);
});

it('hides a small cell of a region but never the total', function () {
    $here = collect(range(1, 3))->map(fn () => publishedCase($this->region));
    $here->each(fn (Beneficiary $family) => oneFigurePaid($family, 7_000));

    oneFigurePaid(publishedCase(regionWithRates()), 5_000);

    // Three families in a village: fewer than five, hidden with their money.
    $village = oneFigureReport(['region_id' => $this->region->id]);

    expect($village['families_helped'])->toBe(['value' => null, 'state' => 'suppressed'])
        ->and($village['support_amount'])->toBe(['value' => null, 'state' => 'suppressed']);

    // The whole: four families, fewer than five too, and every lira, as the
    // front page counts them.
    $whole = oneFigureReport();
    $strip = app(PlatformStats::class)->all();

    expect($whole['families_helped'])->toBe(['value' => 4, 'state' => 'shown'])
        ->and($whole['support_amount'])->toBe(['value' => 26_000, 'state' => 'shown'])
        ->and($strip['beneficiaries'])->toBe(4)
        ->and($strip['disbursed'])->toBe(26_000);
});

it('counts a campaign entered as completed, and not one moved back out of completed', function () {
    $campaign = fn (string $status) => Campaign::factory()->create([
        'is_published' => true,
        'status' => $status,
        'surplus_policy_text_ar' => 'يُنقل الفائض.',
    ]);

    // Entered as completed: its creation is the moment.
    $campaign('completed');

    // Entered as completed outside the application, with no audit row: its
    // creation date stands in.
    Campaign::withoutEvents(fn () => $campaign('completed'));

    // Completed, then moved back: not completed today, whenever it was.
    $reopened = $campaign('awaiting_execution');
    $reopened->update(['status' => 'completed']);
    $reopened->update(['status' => 'awaiting_execution']);

    // Completed twice: counted once, by the latest.
    $twice = $campaign('awaiting_execution');
    $twice->update(['status' => 'completed']);
    $twice->update(['status' => 'awaiting_execution']);
    $twice->update(['status' => 'completed']);

    expect(app(PlatformStats::class)->all()['campaigns_completed'])->toBe(3)
        ->and(oneFigureReport()['campaigns_completed']['value'])->toBe(3)
        // A period that ended before any of it holds none.
        ->and(oneFigureReport(['from' => '2020-01-01', 'to' => '2020-12-31'])['campaigns_completed']['value'])->toBe(0);
});
