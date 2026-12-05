<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Donor;
use App\Services\DonationService;
use App\Services\GeneralMoneyService;

/*
 | T-371 — money already in the association's hand, and the counter it was
 | given for.
 |
 | «ما انا يلي اتبرعت وصلني رسالة منهم انهم اتبرعوا لحملة بس عداد الحملة ما
 | تحدث», 5 December.
 |
 | T-367 closed the hole for every gift given after it and could do nothing
 | for that one: a transfer the association had received and confirmed, which
 | the system held as general money with no screen able to put it on the
 | campaign's counter. I told them it could be done from «توزيع المال العام»
 | and that was wrong — that screen places money on a family and on nothing
 | else. This is the screen that was missing.
 |
 | Nothing new happens to the money. It is the mirror of allocate(): the same
 | row lock, the same balance that cannot be overdrawn, the same refusals.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->treasurer = userWithRole('treasurer');
    $this->donor = Donor::create(['name_ar' => 'متبرع', 'email' => 'giver@example.test']);

    $this->campaign = Campaign::create([
        'beneficiary_id' => publishedCase($this->region)->getKey(),
        'title_ar' => 'تدفئة الشتاء',
        'body_ar' => 'مازوت لعشرين أسرة',
        'goal_amount' => 100_000,
        'currency' => config('sanabel.currency'),
        'wallet_encrypted' => '0922222222',
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
        'status' => 'active',
        'is_published' => true,
    ]);
});

function generalMoneyInHand(int $amount = 40_000, string $ref = 'TRF-IN-HAND'): Donation
{
    $donation = app(DonationService::class)->record([
        'donor_id' => test()->donor->getKey(),
        'amount' => $amount,
        'transaction_ref' => $ref,
        'route' => 'platform',
    ]);

    return app(DonationService::class)->verify($donation, test()->treasurer->getKey())->fresh();
}

it('moves the counter of a campaign the money was already given for', function () {
    $donation = generalMoneyInHand();

    expect($this->campaign->collectedAmount())->toBe(0);

    app(GeneralMoneyService::class)->allocateToCampaign($donation, $this->campaign, 40_000);

    expect($this->campaign->fresh()->collectedAmount())->toBe(40_000)
        ->and($this->campaign->fresh()->progressPercent())->toBe(40);
});

it('names the campaign and the family it was opened for', function () {
    // The same two the basket's own campaign pledge writes, so one transfer
    // placed by hand and one pledged on the site read alike.
    $donation = generalMoneyInHand();

    app(GeneralMoneyService::class)->allocateToCampaign($donation, $this->campaign, 40_000);

    $allocation = DonationAllocation::where('donation_id', $donation->getKey())->sole();

    expect($allocation->campaign_id)->toBe($this->campaign->getKey())
        ->and($allocation->beneficiary_id)->toBe($this->campaign->beneficiary_id)
        ->and($allocation->amount)->toBe(40_000);
});

it('leaves a door’s money on the door, for the association to place by hand', function () {
    // T-263 — a door names no family, so money placed on it names none
    // either: it reads as the door's balance until they choose who it goes to.
    $door = Campaign::create([
        'title_ar' => 'كفالة حلقة قرآنية',
        'body_ar' => 'باب',
        'goal_amount' => 0,
        'currency' => config('sanabel.currency'),
        'wallet_encrypted' => '0933333333',
        'surplus_policy_text_ar' => 'يُصرف على الباب',
        'status' => 'active',
        'is_published' => true,
    ]);

    $donation = generalMoneyInHand();

    app(GeneralMoneyService::class)->allocateToCampaign($donation, $door, 25_000);

    $allocation = DonationAllocation::where('donation_id', $donation->getKey())->sole();

    expect($allocation->beneficiary_id)->toBeNull()
        ->and(app(GeneralMoneyService::class)->doorBalance($door->fresh()))->toBe(25_000);
});

it('takes only part of a transfer, and leaves the rest general', function () {
    $donation = generalMoneyInHand();

    app(GeneralMoneyService::class)->allocateToCampaign($donation, $this->campaign, 15_000);

    expect(app(GeneralMoneyService::class)->remaining($donation->fresh()))->toBe(25_000)
        ->and($this->campaign->fresh()->collectedAmount())->toBe(15_000);
});

it('spends one transfer down to nothing and no further', function () {
    $donation = generalMoneyInHand();
    $service = app(GeneralMoneyService::class);

    $service->allocateToCampaign($donation, $this->campaign, 15_000);
    $service->allocateToCampaign($donation->fresh(), $this->campaign, 25_000);

    expect($service->remaining($donation->fresh()))->toBe(0)
        ->and($this->campaign->fresh()->collectedAmount())->toBe(40_000);

    // And the row drops off the screen that lists money still to be placed.
    expect($service->undistributed()->pluck('id'))->not->toContain($donation->getKey());
});

/*
 | The refusals, which are what a balance is worth.
 */

it('refuses more than the transfer has left', function () {
    $donation = generalMoneyInHand();

    expect(fn () => app(GeneralMoneyService::class)
        ->allocateToCampaign($donation, $this->campaign, 40_001))
        ->toThrow(RuntimeException::class, __('sanabel.general.exceeds_remaining'));

    expect($this->campaign->fresh()->collectedAmount())->toBe(0);
});

it('refuses nothing and less than nothing', function () {
    $donation = generalMoneyInHand();

    foreach ([0, -5_000] as $amount) {
        expect(fn () => app(GeneralMoneyService::class)
            ->allocateToCampaign($donation, $this->campaign, $amount))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('refuses money the association has not confirmed yet', function () {
    // Rule 5 — nothing moves on a claim.
    $pending = app(DonationService::class)->record([
        'donor_id' => $this->donor->getKey(),
        'amount' => 40_000,
        'transaction_ref' => 'TRF-PENDING',
        'route' => 'platform',
    ]);

    expect(fn () => app(GeneralMoneyService::class)
        ->allocateToCampaign($pending, $this->campaign, 10_000))
        ->toThrow(RuntimeException::class, __('sanabel.general.not_general'));
});

it('refuses money a donor had already earmarked', function () {
    /*
     | Earmarked money is the donor's decision, not the association's to move.
     |
     | Written as a row rather than edited into one: rule 5's own guard
     | refuses to update a verified donation at all, which is why this test
     | cannot be arranged the short way — and that refusal is the rule
     | working.
     */
    $earmarked = Donation::create([
        'donor_id' => $this->donor->getKey(),
        'amount' => 40_000,
        'currency' => config('sanabel.currency'),
        'transaction_ref' => 'TRF-EARMARKED',
        'designation' => 'earmarked',
        'status' => 'verified',
        'verified_by' => $this->treasurer->getKey(),
        'verified_at' => now(),
        'route' => 'platform',
        'fund_id' => App\Models\Fund::byKey(App\Models\Fund::OPERATIONAL)->id,
    ]);

    expect(fn () => app(GeneralMoneyService::class)
        ->allocateToCampaign($earmarked, $this->campaign, 10_000))
        ->toThrow(RuntimeException::class, __('sanabel.general.not_general'));
});

it('closes funding when the goal is reached, and does not complete the campaign', function () {
    $donation = generalMoneyInHand(100_000, 'TRF-WHOLE-GOAL');

    app(GeneralMoneyService::class)->allocateToCampaign($donation, $this->campaign, 100_000);

    // The money still has to be moved and its delivery proved, so «مكتملة»
    // is not what reaching a goal means.
    expect($this->campaign->fresh()->status)->toBe('funded');
});

it('stops counting when the transfer behind it is reversed', function () {
    $donation = generalMoneyInHand();
    app(GeneralMoneyService::class)->allocateToCampaign($donation, $this->campaign, 40_000);

    expect($this->campaign->fresh()->collectedAmount())->toBe(40_000);

    app(DonationService::class)->reverse($donation->fresh(), $this->treasurer->getKey(), 'خطأ في الرقم');

    expect($this->campaign->fresh()->collectedAmount())->toBe(0);
});
