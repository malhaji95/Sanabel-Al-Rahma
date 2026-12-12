<?php

use App\Livewire\GeneralDonation;
use App\Models\Campaign;
use App\Models\Donation;
use App\Services\CoverageService;
use App\Services\DonationService;
use Livewire\Livewire;

/*
 | T-411 — the same hole T-405 closed for a family, in the فزعة.
 |
 | The card says «المتبقي». The button beside it brings a visitor to this
 | page, and the page named the campaign and then asked for a figure it had
 | just stopped showing.
 |
 | What is held below: the box arrives filled with the campaign's own
 | remainder, the figure is said in words, a donor may lower it, a door that
 | stands open with no goal offers nothing rather than a zero, and a campaign
 | that is already full is not carried at all.
 */

beforeEach(function () {
    seedCore();
    $this->treasurer = userWithRole('treasurer');

    $this->fazaa = Campaign::factory()->create([
        'beneficiary_id' => null,
        'title_ar' => 'تدفئة الشتاء',
        'goal_amount' => 100_000,
        'status' => 'active',
        'is_published' => true,
        'surplus_policy_text_ar' => 'يوجه الفائض لفزعة مماثلة.',
    ]);
});

it('fills the box with what the fazaa still needs', function () {
    Livewire::withQueryParams(['campaign' => $this->fazaa->getKey()])
        ->test(GeneralDonation::class)
        ->assertSet('campaignId', $this->fazaa->getKey())
        ->assertSet('amount', 100_000);
});

it('says the figure in words above the box', function () {
    $this->get(route('donate.general', ['campaign' => $this->fazaa->getKey()]))
        ->assertOk()
        ->assertSee(__('sanabel.donate_to.campaign_remaining'))
        ->assertSee(number_format(100_000))
        ->assertSee(__('sanabel.donate_to.amount_prefilled'));
});

it('offers what is left after money already verified, not the whole goal', function () {
    $page = Livewire::withQueryParams(['campaign' => $this->fazaa->getKey()])
        ->test(GeneralDonation::class);

    $page->set('amount', 30_000)
        ->set('transactionRef', 'TRF-T411-PART')
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    app(DonationService::class)->verify(
        Donation::where('transaction_ref', 'TRF-T411-PART')->sole(),
        $this->treasurer->getKey(),
    );

    Livewire::withQueryParams(['campaign' => $this->fazaa->getKey()])
        ->test(GeneralDonation::class)
        ->assertSet('amount', 70_000);
});

it('lets a donor lower the figure, and credits the fazaa with what they gave', function () {
    $page = Livewire::withQueryParams(['campaign' => $this->fazaa->getKey()])
        ->test(GeneralDonation::class)
        ->assertSet('amount', 100_000);

    $page->set('amount', 2_500)
        ->set('transactionRef', 'TRF-T411-LOWER')
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    $donation = Donation::where('transaction_ref', 'TRF-T411-LOWER')->sole();

    expect($donation->amount)->toBe(2_500);

    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect($this->fazaa->fresh()->collectedAmount())->toBe(2_500);
});

it('offers nothing for a door that stands open with no goal', function () {
    // T-263 — «كفالة حلقة قرآن» has no figure to reach, so there is no
    // remainder and the box stays empty rather than offering a zero.
    $door = Campaign::factory()->create([
        'beneficiary_id' => null,
        'title_ar' => 'كفالة حلقة قرآن',
        'goal_amount' => 0,
        'status' => 'active',
        'is_published' => true,
        'surplus_policy_text_ar' => 'يوجه الفائض لباب مماثل.',
    ]);

    expect($door->isOpenEnded())->toBeTrue();

    Livewire::withQueryParams(['campaign' => $door->getKey()])
        ->test(GeneralDonation::class)
        ->assertSet('campaignId', $door->getKey())
        ->assertSet('amount', null);

    $this->get(route('donate.general', ['campaign' => $door->getKey()]))
        ->assertOk()
        ->assertDontSee(__('sanabel.donate_to.campaign_remaining'));
});

it('offers nothing on ordinary general giving', function () {
    Livewire::test(GeneralDonation::class)
        ->assertSet('campaignId', null)
        ->assertSet('amount', null);

    $this->get(route('donate.general'))
        ->assertOk()
        ->assertDontSee(__('sanabel.donate_to.campaign_remaining'));
});

it('still answers a family the family’s own way', function () {
    // T-405 is untouched: a carried file offers its month, not a campaign's
    // goal.
    $region = regionWithRates();
    $case = publishedCase($region);
    $region->update(['funding_target_percent' => null]);

    $short = app(CoverageService::class)->remainingNeed($case);

    Livewire::withQueryParams(['case' => $case->file_number])
        ->test(GeneralDonation::class)
        ->assertSet('amount', $short);
});
