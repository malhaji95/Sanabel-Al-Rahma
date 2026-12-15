<?php

use App\Filament\Pages\ImpactReport;
use App\Filament\Pages\OperationalReports;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Distribution;
use App\Models\DistributionItem;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Donor;
use App\Models\Fund;
use App\Models\Referral;
use App\Models\Setting;
use App\Services\DisbursementService;
use App\Services\DistributionService;
use App\Services\DonationService;
use App\Services\DuplicateService;
use Database\Seeders\SettingSeeder;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/*
 | T-436 — item 24: an impact report for large donors and partner bodies. A printed
 | report with aggregate numbers only, no login for its reader, small counts
 | hidden below a threshold the association sets, and the print written to
 | the log. Opened by the directors, the board and finance.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    passTwoFactor();
    $this->director = userWithRole('executive_director');
    $this->actingAs($this->director);
});

/**
 * One request as this account. The panel ties a session to the password of
 * whoever opened it, so each account starts from a fresh one.
 */
function impactOpen(TestCase $test, string $role): TestResponse
{
    $test->flushSession();
    passTwoFactor();

    return $test->actingAs(userWithRole($role))->get('/admin/impact-report');
}

/** @return array<string,array{value:int|null,state:string}>|null */
function impactReport(array $filters = []): ?array
{
    $page = new ImpactReport;
    $page->filters = array_merge([
        'from' => now()->startOfMonth()->toDateString(),
        'to' => now()->toDateString(),
    ], $filters);

    return $page->getReport();
}

/** The value of a shown cell, or the state of one that is not. */
function impactCell(array $report, string $key): int|string
{
    return $report[$key]['state'] === 'shown' ? $report[$key]['value'] : $report[$key]['state'];
}

/** A payment confirmed, gathered, approved and executed, the way the desk does it. */
function impactPaid(Beneficiary $family, int $amount): void
{
    $service = app(DisbursementService::class);
    $line = $service->confirm($family, $amount, userWithRole('case_officer'));
    $order = $service->gather([$line], userWithRole('treasurer'));
    $service->submit($order);
    $service->approve($order, userWithRole('executive_director'));
    $service->execute($line->refresh(), userWithRole('treasurer'), 'TRF-IMP-'.uniqid(), proof: transferProof());
}

/** Verified money in a fund, earmarked for a family (and a campaign). */
function impactEarmarked(Beneficiary $family, int $amount, string $fundKey = Fund::OPERATIONAL, ?Campaign $campaign = null): Donation
{
    $donation = app(DonationService::class)->record([
        'donor_id' => Donor::factory()->create()->id,
        'amount' => $amount,
        'transaction_ref' => 'TRX-IMP-'.uniqid(),
        'fund_id' => Fund::byKey($fundKey)->id,
    ]);

    DonationAllocation::create([
        'donation_id' => $donation->id,
        'beneficiary_id' => $family->id,
        'campaign_id' => $campaign?->id,
        'amount' => $amount,
        'currency' => 'SYP',
        'coverage_month' => now()->startOfMonth(),
    ]);

    return app(DonationService::class)->verify($donation, userWithRole('admin')->id);
}

function impactDistributed(Beneficiary $family, int $amount, string $status = 'executed'): void
{
    $distribution = Distribution::factory()->create(['region_id' => $family->region_id]);

    DistributionItem::create([
        'distribution_id' => $distribution->id,
        'beneficiary_id' => $family->id,
        'amount' => $amount,
        'currency' => 'SYP',
        'status' => $status,
        'executed_at' => $status === 'executed' ? now() : null,
    ]);
}

function impactReferral(Beneficiary $family, string $status = 'used'): void
{
    Referral::factory()->create([
        'beneficiary_id' => $family->id,
        'status' => $status,
        'used_at' => $status === 'used' ? now() : null,
    ]);
}

it('opens to the directors, the board and finance, and to nobody else', function () {
    foreach (['executive_director', 'deputy_executive_director', 'council', 'finance', 'board_director'] as $role) {
        $this->actingAs(userWithRole($role));
        expect(ImpactReport::canAccess())->toBeTrue("{$role} should open the impact report");

        impactOpen($this, $role)->assertOk();
    }

    // The administrator reads the operational reports, not this one.
    foreach (['case_officer', 'treasurer', 'admin', 'donor'] as $role) {
        $this->actingAs(userWithRole($role));
        expect(ImpactReport::canAccess())->toBeFalse("{$role} should not open the impact report");

        impactOpen($this, $role)->assertForbidden();
    }
})->group('AUTH-01');

it('refuses an account limited to a region even when the key is handed to it', function () {
    $supervisor = userWithRole('area_supervisor', ['region_id' => $this->region->id]);
    grantPermission($supervisor, 'view_impact_report', 'area');
    $this->actingAs($supervisor->refresh());

    expect($supervisor->can_('view_impact_report'))->toBeTrue()
        ->and(ImpactReport::canAccess())->toBeFalse();

    $this->get('/admin/impact-report')->assertForbidden();
})->group('AUTH-01');

it('counts each family once, each kind of help on its own line, inside the period only', function () {
    Setting::put('impact_report_min_cell', 1);

    $paid = publishedCase($this->region);
    $card = publishedCase($this->region);
    $outside = publishedCase($this->region);

    // Last month: a payment that is not this period's.
    $this->travelTo(now()->subMonthNoOverflow()->startOfMonth()->addDays(3));
    impactPaid($outside, 7_000);
    $this->travelBack();

    // The same family reached three times is one family.
    impactPaid($paid, 5_000);
    impactPaid($paid, 3_000);
    impactDistributed($paid, 5_000);
    impactReferral($card);

    // What did not happen is not help.
    impactDistributed($outside, 9_000, 'failed');
    impactReferral($outside, 'issued');

    $report = impactReport();

    // T-475 — «الأسر المستفيدة» is the strip's: families a payment reached.
    // The family reached by a health card alone is counted on its own line.
    expect(impactCell($report, 'families_helped'))->toBe(1)
        ->and(impactCell($report, 'support_amount'))->toBe(8_000)
        ->and(impactCell($report, 'distributions_families'))->toBe(1)
        ->and(impactCell($report, 'distributions_amount'))->toBe(5_000)
        ->and(impactCell($report, 'referrals_families'))->toBe(1)
        ->and(impactCell($report, 'referrals_used'))->toBe(1);

    // With no filter, the money out is the operational reports' own figure.
    $operational = new OperationalReports;
    $operational->month = now()->startOfMonth()->toDateString();

    $whole = impactReport(['to' => now()->endOfMonth()->toDateString()]);

    expect(impactCell($whole, 'support_amount'))->toBe($operational->getReport()['money']['disbursed']);
});

it('hides a count below the threshold in a region, and the amount that belongs to it, and names nobody', function () {
    $families = collect(range(1, 3))->map(fn () => publishedCase($this->region));
    $families->each(fn (Beneficiary $family) => impactPaid($family, 7_777));

    // T-475 — the threshold hides a breakdown's cell, not the whole's.
    $report = impactReport(['region_id' => $this->region->id]);

    // The default threshold is five; three families are «fewer than five».
    expect($report['support_amount'])->toBe(['value' => null, 'state' => 'suppressed'])
        ->and($report['families_helped'])->toBe(['value' => null, 'state' => 'suppressed'])
        // A true nought is printed as nought, not as hidden.
        ->and($report['distributions_families'])->toBe(['value' => 0, 'state' => 'shown'])
        ->and($report['referrals_used'])->toBe(['value' => 0, 'state' => 'shown']);

    $html = Livewire::test(ImpactReport::class)->set('filters.region_id', $this->region->id)->html();

    expect($html)->toContain(__('sanabel.impact.suppressed', ['n' => 5]))
        ->and($html)->not->toContain(number_format(3 * 7_777))
        ->and($html)->not->toContain(number_format(7_777));

    foreach ($families as $family) {
        expect($html)->not->toContain($family->file_number)
            ->and($html)->not->toContain($family->first_name.' '.$family->father_name);
    }

    // The association lowers the threshold, and the same figures show.
    Setting::put('impact_report_min_cell', 2);

    $report = impactReport(['region_id' => $this->region->id]);

    expect(impactCell($report, 'families_helped'))->toBe(3)
        ->and(impactCell($report, 'support_amount'))->toBe(3 * 7_777);
});

it('narrows to a region with the places beneath it, archived families included', function () {
    Setting::put('impact_report_min_cell', 1);

    $here = publishedCase($this->region);
    $archived = publishedCase($this->region);
    $elsewhere = publishedCase(regionWithRates());

    impactPaid($here, 6_000);
    impactPaid($archived, 4_000);
    impactPaid($elsewhere, 5_000);
    $archived->delete();

    // The families sit in a village; the filter names the governorate.
    $report = impactReport(['region_id' => $this->region->id]);

    expect(impactCell($report, 'families_helped'))->toBe(2)
        ->and(impactCell($report, 'support_amount'))->toBe(10_000)
        // Donations carry no place.
        ->and(impactCell($report, 'collected'))->toBe('na');
});

it('counts under a fund or a campaign only what that money paid', function () {
    Setting::put('impact_report_min_cell', 1);

    $fromZakat = publishedCase($this->region);
    $fromCampaign = publishedCase($this->region);
    $campaign = Campaign::factory()->create([
        'beneficiary_id' => $fromCampaign->id,
        'is_published' => true,
        'surplus_policy_text_ar' => 'يُنقل الفائض إلى الصندوق العام.',
    ]);

    // Six thousand of zakat behind a payment of nine: the rest is general
    // money with no funding line, and belongs to no fund.
    impactEarmarked($fromZakat, 6_000, Fund::ZAKAT);
    impactPaid($fromZakat, 9_000);

    impactEarmarked($fromCampaign, 4_000, Fund::OPERATIONAL, $campaign);
    impactPaid($fromCampaign, 4_000);

    $zakat = impactReport(['fund_id' => Fund::byKey(Fund::ZAKAT)->id]);

    expect(impactCell($zakat, 'families_helped'))->toBe(1)
        ->and(impactCell($zakat, 'support_amount'))->toBe(6_000)
        ->and(impactCell($zakat, 'collected'))->toBe(6_000)
        // Distributions and health cards carry no fund.
        ->and(impactCell($zakat, 'distributions_amount'))->toBe('na')
        ->and(impactCell($zakat, 'referrals_used'))->toBe('na');

    $byCampaign = impactReport(['campaign_id' => $campaign->id]);

    expect(impactCell($byCampaign, 'families_helped'))->toBe(1)
        ->and(impactCell($byCampaign, 'support_amount'))->toBe(4_000)
        ->and(impactCell($byCampaign, 'collected'))->toBe(4_000)
        ->and(impactCell($byCampaign, 'distributions_families'))->toBe('na');

    // With no filter, both whole payments.
    expect(impactCell(impactReport(), 'support_amount'))->toBe(13_000);

    // And the page draws a figure that does not apply as such, not as nought.
    Livewire::test(ImpactReport::class)
        ->set('filters.campaign_id', $campaign->id)
        ->assertSee(__('sanabel.impact.not_applicable'))
        ->assertSee($campaign->title_ar);
});

it('counts a campaign closed inside the period, and leaves a door out of a region', function () {
    Setting::put('impact_report_min_cell', 1);

    $family = publishedCase($this->region);
    // T-475 — published, as the strip counts them.
    $published = ['is_published' => true, 'status' => 'awaiting_execution', 'surplus_policy_text_ar' => 'يُنقل الفائض.'];
    $closedNow = Campaign::factory()->create(['beneficiary_id' => $family->id] + $published);
    $door = Campaign::factory()->create(['beneficiary_id' => null] + $published);
    $closedBefore = Campaign::factory()->create(['beneficiary_id' => $family->id] + $published);

    $this->travelTo(now()->subMonthNoOverflow()->startOfMonth()->addDays(3));
    $closedBefore->update(['status' => 'completed']);
    $this->travelBack();

    $closedNow->update(['status' => 'completed']);
    $door->update(['status' => 'completed']);

    expect(impactCell(impactReport(), 'campaigns_completed'))->toBe(2)
        ->and(impactCell(impactReport(['region_id' => $this->region->id]), 'campaigns_completed'))->toBe(1)
        ->and(impactCell(impactReport(['campaign_id' => $door->id]), 'campaigns_completed'))->toBe(1);
});

it('writes the print to the log once, with the filters and nothing about a family', function () {
    $family = publishedCase($this->region);
    impactPaid($family, 8_000);

    $before = AuditLog::count();

    // Opening and filtering are reads, and are not written down.
    $page = Livewire::test(ImpactReport::class)
        ->set('filters.region_id', $this->region->id);

    expect(AuditLog::count())->toBe($before);

    $page->callAction('print');

    $printed = AuditLog::where('action', 'exported')->get();

    expect(AuditLog::count())->toBe($before + 1)
        ->and($printed)->toHaveCount(1);

    $row = $printed->sole();

    expect($row->risk)->toBe('high')
        ->and($row->entity_type)->toBe(ImpactReport::class)
        ->and($row->entity_id)->toBeNull()
        ->and($row->actor_id)->toBe($this->director->id)
        ->and($row->after_json)->toBe([
            'source' => 'impact_report',
            'format' => 'print',
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
            'region_id' => $this->region->id,
        ]);

    expect(json_encode($row->after_json))->not->toContain($family->file_number);
});

it('lets nobody without the key print it', function () {
    $this->actingAs(userWithRole('treasurer'));

    Livewire::test(ImpactReport::class)->assertForbidden();

    expect(AuditLog::where('action', 'exported')->count())->toBe(0);
});

it('seeds the threshold at five and leaves an edited one alone', function () {
    expect(Setting::value('impact_report_min_cell'))->toBe(5);

    Setting::put('impact_report_min_cell', 8);
    (new SettingSeeder)->run();
    Setting::forgetLoaded();

    expect(Setting::value('impact_report_min_cell'))->toBe(8);
});

/*
 | T-449 — the review of T-436.
 */

it('keeps a past distribution in its own month when the family is merged later', function () {
    Setting::put('impact_report_min_cell', 1);

    $family = publishedCase($this->region);
    $duplicate = publishedCase($this->region);
    $lastMonth = now()->subMonthNoOverflow()->startOfMonth()->addDays(3);

    $this->travelTo($lastMonth);
    $item = DistributionItem::create([
        'distribution_id' => Distribution::factory()->create(['region_id' => $duplicate->region_id])->id,
        'beneficiary_id' => $duplicate->id,
        'amount' => 9_000,
        'currency' => 'SYP',
    ]);
    app(DistributionService::class)->execute($item, 0);
    $this->travelBack();

    expect($item->fresh()->executed_at->isSameDay($lastMonth))->toBeTrue();

    $then = [
        'from' => $lastMonth->copy()->startOfMonth()->toDateString(),
        'to' => $lastMonth->copy()->endOfMonth()->toDateString(),
    ];

    app(DuplicateService::class)->merge($family, $duplicate, userWithRole('admin'));

    expect($item->fresh()->beneficiary_id)->toBe($family->id)
        ->and(impactCell(impactReport($then), 'distributions_amount'))->toBe(9_000)
        ->and(impactCell(impactReport(), 'distributions_amount'))->toBe(0);
});

it('hides the money collected when it came from fewer donations than the threshold', function () {
    $family = publishedCase($this->region);
    $zakat = Fund::byKey(Fund::ZAKAT)->id;

    // One gift to the zakat fund this month: its total is that donor's gift.
    impactEarmarked($family, 123_456, Fund::ZAKAT);

    expect(impactReport(['fund_id' => $zakat])['collected'])->toBe(['value' => null, 'state' => 'suppressed']);

    foreach (range(1, 4) as $n) {
        impactEarmarked($family, 1_000, Fund::ZAKAT);
    }

    expect(impactCell(impactReport(['fund_id' => $zakat]), 'collected'))->toBe(127_456);
});

it('offers in its campaign filter only a campaign that was published', function () {
    $shown = Campaign::factory()->create(['title_ar' => 'حملة منشورة', 'is_published' => true, 'surplus_policy_text_ar' => 'يُنقل الفائض.']);
    $draft = Campaign::factory()->create(['title_ar' => 'مسودة حملة لم تُنشر', 'is_published' => false]);

    $page = Livewire::test(ImpactReport::class);
    $options = $page->instance()->form->getFlatFields(withHidden: true)['campaign_id']->getOptions();

    expect($options)->toHaveKey($shown->id)
        ->not->toHaveKey($draft->id);

    // Nor printed in the heading when a request names it anyway.
    $page->set('filters.campaign_id', $draft->id)
        ->assertDontSee($draft->title_ar);
});
