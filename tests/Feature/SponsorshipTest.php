<?php

use App\Models\AppNotification;
use App\Models\Donor;
use App\Models\Sponsorship;
use App\Models\SponsorshipInstallment;
use App\Services\CoverageService;
use App\Services\RankingService;
use App\Services\SponsorshipService;

beforeEach(function () {
    seedCore();
});

it('cannot create a sponsorship without an end date', function () {
    $region = regionWithRates();
    $family = publishedCase($region);

    expect(fn () => app(SponsorshipService::class)->create([
        'donor_id' => Donor::factory()->create()->id,
        'beneficiary_id' => $family->id,
        'amount' => 20_000,
        'start_date' => now()->toDateString(),
        'end_date' => null,
    ]))->toThrow(RuntimeException::class);

    expect(Sponsorship::count())->toBe(0);
});

it('generates one installment for every month in the range', function () {
    $region = regionWithRates();
    $family = publishedCase($region);

    $sponsorship = app(SponsorshipService::class)->create([
        'donor_id' => Donor::factory()->create()->id,
        'beneficiary_id' => $family->id,
        'amount' => 20_000,
        'start_date' => '2026-01-15',
        'end_date' => '2026-06-10',
    ]);

    expect($sponsorship->installments)->toHaveCount(6)
        ->and($sponsorship->installments->pluck('period')->all())
        ->toBe(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'])
        ->and($sponsorship->installments->every(fn ($i) => $i->amount === 20_000))->toBeTrue();
});

it('does not let an unpaid installment change coverage or hide the case', function () {
    $region = regionWithRates();
    $family = publishedCase($region);

    app(SponsorshipService::class)->create([
        'donor_id' => Donor::factory()->create()->id,
        'beneficiary_id' => $family->id,
        'amount' => 20_000,
        'start_date' => now()->startOfMonth()->toDateString(),
        'end_date' => now()->startOfMonth()->addMonths(3)->toDateString(),
    ]);

    expect(app(CoverageService::class)->confirmedSupport($family->fresh()))->toBe(0)
        ->and(app(RankingService::class)->rank($family->fresh())['eligible'])->toBeTrue()
        ->and(app(RankingService::class)->fundingList('monthly')->pluck('beneficiary_id'))
        ->toContain($family->id);
});

it('lapses a sponsorship after two consecutive unpaid installments and returns the family to the list', function () {
    $region = regionWithRates();
    $family = publishedCase($region);

    $sponsorship = app(SponsorshipService::class)->create([
        'donor_id' => Donor::factory()->create()->id,
        'beneficiary_id' => $family->id,
        'amount' => 20_000,
        'start_date' => now()->subMonths(5)->startOfMonth()->toDateString(),
        'end_date' => now()->addMonths(3)->startOfMonth()->toDateString(),
    ]);

    // The oldest installment was paid; the two after it were not.
    $due = $sponsorship->installments()->orderBy('due_date')->get();
    $due->first()->forceFill(['status' => 'paid'])->save();

    $result = app(SponsorshipService::class)->markOverdueAndLapse();

    expect($result['overdue'])->toBeGreaterThanOrEqual(2)
        ->and($sponsorship->fresh()->status)->toBe('lapsed')
        ->and(app(SponsorshipService::class)->consecutiveUnpaid($sponsorship->fresh()))->toBeGreaterThanOrEqual(2)
        ->and(app(RankingService::class)->fundingList('monthly')->pluck('beneficiary_id'))
        ->toContain($family->id);
});

it('reminds the donor before the due date, once', function () {
    $region = regionWithRates();
    $family = publishedCase($region);
    $user = userWithRole('donor');
    $donor = Donor::factory()->create(['user_id' => $user->id]);

    app(SponsorshipService::class)->create([
        'donor_id' => $donor->id,
        'beneficiary_id' => $family->id,
        'amount' => 20_000,
        'start_date' => now()->startOfMonth()->toDateString(),
        'end_date' => now()->startOfMonth()->toDateString(),
    ]);

    // Standing on the last day of the month, the single installment is due now.
    $this->travelTo(now()->endOfMonth()->subDay());

    expect(app(SponsorshipService::class)->sendReminders())->toBe(1)
        ->and(app(SponsorshipService::class)->sendReminders())->toBe(0)
        ->and(AppNotification::where('template_key', 'sponsorship_due')->exists())->toBeTrue()
        ->and(SponsorshipInstallment::whereNotNull('reminded_at')->count())->toBe(1);
});

/*
 | T-366 — the order months are read in, and the order they are counted in.
 |
 | The relation had none, so the rows came back in whatever order the database
 | happened to hold them — and a run of the suite returned «May, June,
 | January», which reads as a mistake in the data rather than a mistake in a
 | query. Worse: the lapse rule walks backwards from the most recent due
 | installment, and it was walking an order nothing had defined.
 |
 | So the relation carries the reading order, and the walk clears it and says
 | its own. Both halves are held here, because fixing one by breaking the
 | other is exactly what happened on the way to this.
 */

it('reads a sponsorship’s months in the order a person reads them', function () {
    $sponsorship = app(SponsorshipService::class)->create([
        'donor_id' => Donor::factory()->create()->id,
        'beneficiary_id' => publishedCase(regionWithRates())->id,
        'amount' => 20_000,
        'start_date' => '2026-01-15',
        'end_date' => '2026-06-10',
    ]);

    // Touched out of order, so no physical order can be mistaken for the
    // right one.
    $sponsorship->installments()->reorder()->get()
        ->sortByDesc('period')
        ->each(fn ($i) => $i->touch());

    expect($sponsorship->fresh()->installments->pluck('period')->all())
        ->toBe(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06']);
});

it('still counts the unpaid run backwards from the most recent one', function () {
    $sponsorship = app(SponsorshipService::class)->create([
        'donor_id' => Donor::factory()->create()->id,
        'beneficiary_id' => publishedCase(regionWithRates())->id,
        'amount' => 20_000,
        'start_date' => now()->subMonths(4)->startOfMonth()->toDateString(),
        'end_date' => now()->addMonth()->endOfMonth()->toDateString(),
    ]);

    // The oldest paid, the two most recent not: a run of two, and an order
    // that reads forwards would have found a run of nothing.
    $due = $sponsorship->installments()->reorder('due_date', 'asc')
        ->whereDate('due_date', '<=', now()->toDateString())->get();

    $due->take($due->count() - 2)->each(fn ($i) => $i->forceFill(['status' => 'paid'])->save());

    expect(app(SponsorshipService::class)->consecutiveUnpaid($sponsorship->fresh()))->toBe(2);
});
