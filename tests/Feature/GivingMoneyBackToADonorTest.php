<?php

use App\Filament\Pages\ImpactReport;
use App\Filament\Pages\OperationalReports;
use App\Filament\Resources\DonationRefundResource\Pages\ListDonationRefunds;
use App\Filament\Widgets\OverviewStats;
use App\Livewire\DonorBasket;
use App\Models\Campaign;
use App\Models\DisbursementFunding;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\DonationRefund;
use App\Models\Donor;
use App\Models\FeeRule;
use App\Models\Fund;
use App\Models\Setting;
use App\Services\BasketService;
use App\Services\CoverageService;
use App\Services\DisbursementService;
use App\Services\DonationRefundService;
use App\Services\DonationService;
use App\Services\GeneralMoneyService;
use App\Services\PlatformStats;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
 | T-434 — item 21. «فائضة الحملة لا يرد. يرد مبلغ الخطأ. او عند الغاء.
 | ويتحمل المتبرع رسوم إعادة المبلغ. ويبقى بالصندوق العام ألا اذا طلب
 | المتبرع رده.»
 |
 | A campaign's surplus moves to the general fund and is never refunded. A
 | wrong amount or a cancellation stays in the general fund unless the donor
 | asks; when they ask in time, the unspent part goes back, less the fee of
 | sending it, by three different people, as a linked reversal row.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->case = publishedCase($this->region);

    $this->finance = userWithRole('finance');
    $this->director = userWithRole('executive_director');
    $this->treasurer = userWithRole('treasurer');
    $this->officer = userWithRole('case_officer', ['region_id' => $this->region->id]);

    $this->refunds = app(DonationRefundService::class);
    $this->general = app(GeneralMoneyService::class);

    // T-449 — a refund goes out only through a channel with a fee rule; the
    // bank charges nothing here.
    FeeRule::create(['channel' => 'bank', 'percent_bp' => 0, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);
});

/** Prepared, reviewed and executed by three people. */
function refundedInFull(DonationRefund $refund, $test, string $ref): DonationRefund
{
    $test->refunds->approve($refund, $test->director);
    $test->refunds->execute($refund->fresh(), $test->treasurer, $ref, transferProof());

    return $refund->fresh();
}

function refundCampaign(array $attributes = []): Campaign
{
    return Campaign::create(array_merge([
        'title_ar' => 'حملة الشتاء',
        'body_ar' => 'مازوت لعشرين أسرة',
        'goal_amount' => 100_000,
        'currency' => config('sanabel.currency'),
        'wallet_encrypted' => '0922222222',
        'surplus_policy_text_ar' => 'ما يزيد يُنقل إلى الصندوق العام.',
        'status' => 'active',
        'is_published' => true,
    ], $attributes));
}

/** Verified money a visitor gave to a campaign. */
function givenToCampaign(Campaign $campaign, int $amount): Donation
{
    $donation = app(DonationService::class)->record([
        'donor_id' => Donor::factory()->create(['wallet_encrypted' => '0933000000'])->id,
        'campaign_id' => $campaign->getKey(),
        'amount' => $amount,
        'transaction_ref' => 'CMP-'.uniqid(),
    ]);

    return app(DonationService::class)->verify($donation, userWithRole('admin')->id);
}

/** Verified money a signed-in donor pledged to a campaign through the basket: earmarked. */
function pledgedToCampaign(Campaign $campaign, int $amount): Donation
{
    $donor = Donor::factory()->create();
    $basket = app(BasketService::class)->openFor($donor);

    app(BasketService::class)->addCampaign($basket, $campaign, $amount);
    app(BasketService::class)->reserve($basket);

    $donation = app(DonationService::class)->record([
        'donor_id' => $donor->id,
        'basket_id' => $basket->id,
        'amount' => $amount,
        'transaction_ref' => 'PLG-'.uniqid(),
    ]);

    return app(DonationService::class)->verify($donation, userWithRole('admin')->id);
}

/** Verified money earmarked for one family. */
function givenToFamily($case, int $amount, array $attributes = []): Donation
{
    $donation = Donation::factory()->create(array_merge([
        'fund_id' => Fund::where('can_fund_families', true)->value('id'),
        'amount' => $amount,
        'status' => 'verified',
        'verified_at' => now(),
        'designation' => 'earmarked',
    ], $attributes));

    DonationAllocation::create([
        'donation_id' => $donation->id,
        'beneficiary_id' => $case->id,
        'amount' => $amount,
        'currency' => 'SYP',
    ]);

    return $donation;
}

function askBack(Donation $donation, $by, array $data = []): DonationRefund
{
    return app(DonationRefundService::class)->prepare($donation, $by, array_merge([
        'reason' => 'wrong_amount',
        'requested_on' => now()->toDateString(),
        'gross' => $donation->amount,
        'channel' => 'bank',
        'wallet' => '0933000000',
    ], $data));
}

it('releases a completed campaign’s unspent money to the general fund, and never refunds it as surplus', function () {
    // T-476 — T-434 as built: the Sharia hold lifted, as the ruling may.
    Setting::put('sharia_hold', false);

    $campaign = refundCampaign();
    // Earmarked by the donor, through the basket: not the association's to
    // move while the campaign runs.
    $second = pledgedToCampaign($campaign, 40_000);
    $first = givenToCampaign($campaign, 60_000);

    expect($second->designation)->toBe('earmarked')
        ->and($this->general->placeable($second))->toBeFalse();

    // Fifty thousand of the first gift was spent on what the campaign was for.
    DB::table('donation_allocations')->where('donation_id', $first->id)->update(['drawn_amount' => 50_000]);
    $campaign->forceFill(['status' => 'completed'])->save();

    expect($this->general->campaignSurplus($campaign))->toBe(50_000);

    $released = $this->general->releaseCampaignSurplus($campaign, $this->director);

    expect($released)->toBe(50_000)
        ->and($campaign->fresh()->collectedAmount())->toBe(50_000)
        ->and($campaign->fresh()->status)->toBe('completed')
        ->and($this->general->remaining($first))->toBe(10_000)
        ->and($this->general->remaining($second))->toBe(40_000)
        ->and($this->general->undistributed()->pluck('id')->all())->toContain($first->id, $second->id);

    // Released, the earmarked pledge is general money and can be placed.
    $this->general->allocate($second->fresh(), $this->case, 5_000, now(), $this->treasurer);

    expect($this->general->remaining($second))->toBe(35_000);

    // Surplus is never a reason to give money back.
    expect(fn () => askBack($second, $this->finance, ['reason' => 'campaign_cancelled']))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.surplus_never_refunded'));

    expect(Donation::whereNotNull('reversal_of_id')->count())->toBe(0);
});

it('leaves a cancelled campaign’s money in the general fund when nobody asks', function () {
    // T-476 — T-434 as built: the Sharia hold lifted, as the ruling may.
    Setting::put('sharia_hold', false);

    $campaign = refundCampaign();
    $donation = givenToCampaign($campaign, 40_000);

    $campaign->update(['status' => 'cancelled']);

    expect($campaign->fresh()->cancelled_at)->not->toBeNull();

    $this->general->releaseCampaignSurplus($campaign->fresh(), $this->director);

    // Nothing went back to anybody: the money waits to be placed.
    expect(Donation::where('reversal_of_id', $donation->id)->exists())->toBeFalse()
        ->and($this->general->remaining($donation))->toBe(40_000)
        ->and($campaign->fresh()->collectedAmount())->toBe(0);

    $this->general->allocate($donation, $this->case, 10_000, now(), $this->treasurer);

    expect($this->general->remaining($donation))->toBe(30_000);
});

it('gives back only the unspent part, less the fee the donor bears, as a linked reversal row', function () {
    FeeRule::create(['channel' => 'shamcash', 'percent_bp' => 100, 'fixed_amount' => 500, 'effective_from' => now()->subYear()]);

    $donation = givenToFamily($this->case, 30_000);
    app(DisbursementService::class)->confirm($this->case, 10_000, $this->officer);

    expect($this->refunds->unspent($donation))->toBe(20_000);

    // More than what nobody spent is refused.
    expect(fn () => askBack($donation, $this->finance, ['gross' => 30_000]))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.over_unspent'));

    $refund = askBack($donation, $this->finance, ['gross' => 20_000, 'channel' => 'shamcash']);

    // 1% of 20,000 and 500 flat, taken from what the donor receives.
    expect($refund->fee_amount)->toBe(700)
        ->and($refund->net_amount)->toBe(19_300);

    $this->refunds->approve($refund, $this->director);
    $this->refunds->execute($refund->fresh(), $this->treasurer, 'BACK-1', transferProof());

    $refund->refresh();
    $reversal = $refund->reversal;

    expect($refund->status)->toBe('executed')
        ->and($reversal->reversal_of_id)->toBe($donation->id)
        ->and($reversal->amount)->toBe(20_000)
        ->and($reversal->status)->toBe('verified')
        ->and($refund->proof_media_id)->not->toBeNull();

    // The original is untouched: its amount, its status.
    expect($donation->fresh()->amount)->toBe(30_000)
        ->and($donation->fresh()->status)->toBe('verified')
        ->and($this->refunds->unspent($donation->fresh()))->toBe(0);

    // The whole of a donation going back marks it reversed.
    $whole = givenToFamily($this->case, 8_000);
    $back = askBack($whole, $this->finance);
    $this->refunds->approve($back, $this->director);
    $this->refunds->execute($back->fresh(), $this->treasurer, 'BACK-2', transferProof());

    expect($whole->fresh()->status)->toBe('reversed')
        ->and($back->fresh()->fee_amount)->toBe(0)
        ->and($back->fresh()->net_amount)->toBe(8_000);
});

it('takes the refunded part off the counters, so it can no longer be drawn for the family', function () {
    $donation = givenToFamily($this->case, 30_000);
    $coverage = app(CoverageService::class);

    expect($coverage->confirmedSupport($this->case))->toBe(30_000);

    $refund = askBack($donation, $this->finance, ['gross' => 25_000]);
    $this->refunds->approve($refund, $this->director);
    $this->refunds->execute($refund->fresh(), $this->treasurer, 'BACK-3', transferProof());

    expect($coverage->confirmedSupport($this->case))->toBe(5_000);

    // A payment of 10,000 finds 5,000 of this donor's money and no more.
    $line = app(DisbursementService::class)->confirm($this->case, 10_000, $this->officer);

    expect((int) DisbursementFunding::where('disbursement_id', $line->id)->sum('amount'))->toBe(5_000);

    // And a campaign's counter drops by exactly the part given back.
    $campaign = refundCampaign();
    $gift = givenToCampaign($campaign, 40_000);
    givenToCampaign($campaign, 20_000);

    $back = askBack($gift, $this->finance, ['gross' => 15_000]);
    $this->refunds->approve($back, $this->director);
    $this->refunds->execute($back->fresh(), $this->treasurer, 'BACK-4', transferProof());

    expect($campaign->fresh()->collectedAmount())->toBe(45_000);
});

it('refuses a request outside the window, and follows the association’s setting', function () {
    $late = givenToFamily($this->case, 10_000, ['verified_at' => now()->subDays(31)]);

    expect(fn () => askBack($late, $this->finance))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.window_closed', ['days' => 30]));

    Setting::updateOrCreate(['key' => 'refund_request_days'], ['value_json' => 60]);

    expect(askBack($late, $this->finance)->status)->toBe('prepared');

    // A cancelled campaign's window runs from the day it was cancelled.
    Setting::updateOrCreate(['key' => 'refund_request_days'], ['value_json' => 30]);
    $campaign = refundCampaign();
    $old = givenToCampaign($campaign, 20_000);
    Donation::whereKey($old->id)->toBase()->update(['verified_at' => now()->subDays(45)]);
    $campaign->update(['status' => 'cancelled']);

    expect(fn () => askBack($old->fresh(), $this->finance))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.window_closed', ['days' => 30]));

    expect(askBack($old->fresh(), $this->finance, ['reason' => 'campaign_cancelled'])->status)->toBe('prepared');
});

it('takes three different people: prepare, review, execute', function () {
    $donation = givenToFamily($this->case, 10_000);
    $refund = askBack($donation, $this->treasurer);

    expect($this->treasurer->can('approve', $refund))->toBeFalse()
        ->and($this->director->can('approve', $refund))->toBeTrue()
        ->and(fn () => $this->refunds->approve($refund, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.no_same_hand'));

    $this->refunds->approve($refund, $this->director);
    $refund->refresh();

    // Neither the one who prepared it nor the one who reviewed it sends it.
    expect($this->treasurer->can('execute', $refund))->toBeFalse()
        ->and(fn () => $this->refunds->execute($refund, $this->treasurer, 'X', transferProof()))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.no_same_hand'))
        ->and(fn () => $this->refunds->execute($refund, $this->director, 'X', transferProof()))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.no_same_hand'));

    $other = userWithRole('treasurer');
    expect($other->can('execute', $refund))->toBeTrue();

    // And the database says the same to a hand on the console.
    // Each inside a savepoint, so the first refusal does not hide the second.
    expect(fn () => DB::transaction(fn () => DB::table('donation_refunds')->where('id', $refund->id)
        ->update(['executed_by' => $refund->prepared_by])))
        ->toThrow(QueryException::class, 'donation_refunds_executor_is_a_third');

    expect(fn () => DB::transaction(fn () => DB::table('donation_refunds')->where('id', $refund->id)
        ->update(['reviewed_by' => $refund->prepared_by])))
        ->toThrow(QueryException::class, 'donation_refunds_reviewer_is_another');
});

it('refuses to send a refund when part of the money was spent after it was prepared', function () {
    $donation = givenToFamily($this->case, 30_000);
    $refund = askBack($donation, $this->finance);
    $this->refunds->approve($refund, $this->director);

    app(DisbursementService::class)->confirm($this->case, 10_000, $this->officer);

    expect(fn () => $this->refunds->execute($refund->fresh(), $this->treasurer, 'BACK-5', transferProof()))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.unspent_changed'));

    expect(Donation::where('reversal_of_id', $donation->id)->exists())->toBeFalse()
        ->and($refund->fresh()->status)->toBe('approved');
});

it('holds one refund per donation, and closes the old full reversal once one exists', function () {
    $donation = givenToFamily($this->case, 10_000);
    askBack($donation, $this->finance, ['gross' => 4_000]);

    expect(fn () => askBack($donation, $this->finance, ['gross' => 1_000]))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.one_live'));

    expect(fn () => DB::transaction(fn () => DB::table('donation_refunds')->insert([
        'donation_id' => $donation->id, 'reason' => 'wrong_amount', 'requested_on' => now()->toDateString(),
        'channel' => 'bank', 'wallet_encrypted' => 'x', 'gross_amount' => 1_000, 'fee_amount' => 0,
        'net_amount' => 1_000, 'currency' => 'SYP', 'status' => 'prepared',
        'prepared_by' => $this->finance->id, 'prepared_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'donation_refunds_one_live');

    expect($this->finance->can('reverse', $donation->fresh()))->toBeFalse()
        ->and(fn () => app(DonationService::class)->reverse($donation, $this->finance->id, 'خطأ'))
        ->toThrow(RuntimeException::class, __('sanabel.donations.reverse_blocked'));

    // One reversal row per donation, in the database itself.
    $other = givenToFamily($this->case, 5_000);
    app(DonationService::class)->reverse($other, $this->finance->id, 'خطأ');

    expect(fn () => DB::transaction(fn () => Donation::create([
        'donor_id' => $other->donor_id, 'amount' => 5_000, 'currency' => 'SYP',
        'transaction_ref' => 'SECOND-REV', 'status' => 'verified', 'verified_at' => now(),
        'fund_id' => $other->fund_id, 'reversal_of_id' => $other->id,
    ])))->toThrow(QueryException::class, 'donations_one_reversal_each');
});

it('shows the policy, with the association’s days, where a donor gives', function () {
    Setting::updateOrCreate(['key' => 'refund_request_days'], ['value_json' => 45]);
    $policy = __('sanabel.refund_policy.body', ['days' => 45]);

    $campaign = refundCampaign();

    $this->get('/campaigns/'.$campaign->getKey())->assertOk()->assertSee($policy);
    $this->get('/donate')->assertOk()->assertSee($policy);

    $user = userWithRole('donor');
    $donor = Donor::factory()->create(['user_id' => $user->id]);
    $baskets = app(BasketService::class);
    $basket = $baskets->openFor($donor);
    $baskets->addItem($basket, $this->case, 5_000);
    $baskets->reserve($basket);

    Livewire::actingAs($user->refresh())
        ->test(DonorBasket::class)
        ->assertSee($policy);
});

/*
 | T-449 — the review of T-434.
 */

it('takes a partial refund off every money total, in the month of the original', function () {
    Setting::put('impact_report_min_cell', 1);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $donation = givenToFamily($this->case, 60_000);
    refundedInFull(askBack($donation, $this->finance, ['gross' => 30_000]), $this, 'BACK-T1');

    // The original stays verified at its full amount, as a partial refund leaves it.
    expect($donation->fresh()->status)->toBe('verified');

    // The public strip.
    Cache::forget('platform.stats.v2');
    expect(app(PlatformStats::class)->all()['donated'])->toBe(30_000);

    // The dashboard's money of the month.
    $this->actingAs($this->director);
    $money = (new ReflectionMethod(OverviewStats::class, 'money'))->invoke(new OverviewStats);
    $earmarked = collect($money)->first(fn ($stat) => (string) $stat->getLabel() === __('sanabel.dashboard.earmarked_this_month'));
    expect($earmarked->getValue())->toBe(number_format(30_000));

    // The operational reports.
    $operational = new OperationalReports;
    $operational->month = now()->startOfMonth()->toDateString();
    $report = $operational->getReport()['money'];

    expect($report['collected'])->toBe(30_000)
        ->and($report['earmarked'])->toBe(30_000)
        ->and($report['reversed'])->toBe(30_000);

    // The impact report.
    $impact = new ImpactReport;
    $impact->filters = ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()];

    expect($impact->getReport()['collected'])->toBe(['value' => 30_000, 'state' => 'shown']);

    // A full refund is taken off once, not twice.
    $whole = givenToFamily($this->case, 8_000);
    refundedInFull(askBack($whole, $this->finance), $this, 'BACK-T2');

    Cache::forget('platform.stats.v2');
    expect(app(PlatformStats::class)->all()['donated'])->toBe(30_000)
        ->and($operational->getReport()['money']['collected'])->toBe(30_000);
});

it('shows the hand that sends a refund where to send it, and nobody else, and opens its proof', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    $donation = givenToFamily($this->case, 10_000);
    $refund = askBack($donation, $this->finance, ['wallet' => '0944123456']);
    $this->refunds->approve($refund, $this->director);
    $refund->refresh();

    // The director reviewed it and does not send it: no wallet for them.
    $this->actingAs($this->director);
    Livewire::test(ListDonationRefunds::class)
        ->assertTableActionHidden('execute', $refund)
        ->assertDontSee('0944123456');

    $sender = userWithRole('treasurer');
    $this->actingAs($sender);
    Livewire::test(ListDonationRefunds::class)
        ->mountTableAction('execute', $refund)
        ->assertSee('0944123456')
        ->assertSee(__('sanabel.refund.fields.channel'))
        ->assertSee('bank');

    $this->refunds->execute($refund->fresh(), $sender, 'BACK-T3', transferProof());
    $refund->refresh();

    Livewire::test(ListDonationRefunds::class)
        ->assertTableActionVisible('proof', $refund)
        ->callTableAction('proof', $refund)
        ->assertRedirect();
});

it('never gives back a completed campaign’s money, whatever reason is typed', function () {
    // T-476 — T-434 as built: the Sharia hold lifted, as the ruling may.
    Setting::put('sharia_hold', false);

    $campaign = refundCampaign();
    $gift = givenToCampaign($campaign, 40_000);
    $campaign->forceFill(['status' => 'completed'])->save();

    foreach (['donation_cancelled', 'wrong_amount'] as $reason) {
        expect(fn () => askBack($gift, $this->finance, ['reason' => $reason]))
            ->toThrow(RuntimeException::class, __('sanabel.refund.refused.surplus_never_refunded'));
    }

    // Released to the general fund, it is still the campaign's surplus.
    $this->general->releaseCampaignSurplus($campaign, $this->director);

    expect(fn () => askBack($gift->fresh(), $this->finance, ['reason' => 'wrong_amount']))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.surplus_never_refunded'))
        ->and($this->refunds->mayPrepare($gift->fresh()))->toBeFalse();

    // And a campaign that completes after the refund was prepared stops it there.
    $running = refundCampaign();
    $other = givenToCampaign($running, 20_000);
    $refund = askBack($other, $this->finance, ['reason' => 'donation_cancelled']);
    $running->forceFill(['status' => 'completed'])->save();

    expect(fn () => $this->refunds->approve($refund, $this->director))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.surplus_never_refunded'));

    expect(Donation::whereNotNull('reversal_of_id')->count())->toBe(0);
});

it('sends a refund only through a channel the association wrote a fee rule for', function () {
    FeeRule::create(['channel' => 'shamcash', 'percent_bp' => 100, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);
    FeeRule::create(['channel' => 'later', 'percent_bp' => 100, 'fixed_amount' => 0, 'effective_from' => now()->addMonth()]);

    $donation = givenToFamily($this->case, 10_000);

    // A typo would have cost the donor no fee, and the association the fee.
    foreach (['ShamCash', 'later', ''] as $channel) {
        expect(fn () => askBack($donation, $this->finance, ['channel' => $channel]))
            ->toThrow(RuntimeException::class, __('sanabel.refund.refused.channel_unknown'));
    }

    expect(DonationRefundService::channels())->toBe(['bank' => 'bank', 'shamcash' => 'shamcash'])
        ->and(askBack($donation, $this->finance, ['channel' => 'shamcash'])->fee_amount)->toBe(100);
});

it('refuses a request dated after today', function () {
    $donation = givenToFamily($this->case, 10_000);

    expect(fn () => askBack($donation, $this->finance, ['requested_on' => now()->addDay()->toDateString()]))
        ->toThrow(RuntimeException::class, __('sanabel.refund.refused.requested_in_future'));

    expect(DonationRefund::count())->toBe(0);
});

it('stops the release with a clear message where a donation already holds two reversal rows', function () {
    $migration = require base_path('database/migrations/2026_12_14_010000_a_donor_asks_for_the_unspent_part_back.php');

    // As the old reversal could leave it, before the index existed.
    if (DB::getDriverName() === 'pgsql') {
        DB::statement('DROP INDEX donations_one_reversal_each');
    } else {
        // T-453 — MariaDB's foreign key on reversal_of_id leans on the unique
        // index; a plain one takes its place, as before the migration.
        DB::statement('CREATE INDEX donations_reversal_of_id_plain ON donations (reversal_of_id)');
        DB::statement('DROP INDEX donations_one_reversal_each ON donations');
    }

    $donation = givenToFamily($this->case, 5_000);

    foreach (['REV-A', 'REV-B'] as $ref) {
        Donation::create([
            'donor_id' => $donation->donor_id, 'amount' => 5_000, 'currency' => 'SYP',
            'transaction_ref' => $ref, 'status' => 'verified', 'verified_at' => now(),
            'fund_id' => $donation->fund_id, 'reversal_of_id' => $donation->id,
        ]);
    }

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, '1 donation(s) carry more than one reversal row');

    expect(Schema::hasIndex('donations', 'donations_one_reversal_each'))->toBeFalse();
});
