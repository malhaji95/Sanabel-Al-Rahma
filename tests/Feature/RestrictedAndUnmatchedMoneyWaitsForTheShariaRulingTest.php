<?php

use App\Filament\Pages\AllocateGeneralMoney;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\DonationResource\Pages\ListDonations;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\DisbursementFunding;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Donor;
use App\Models\GiftCard;
use App\Models\Setting;
use App\Services\BasketService;
use App\Services\CoverageService;
use App\Services\DisbursementService;
use App\Services\DonationService;
use App\Services\GeneralMoneyService;
use App\Services\GiftService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

/*
 | T-476 — «تمت إحالة البندين 21 و22 إلى الهيئة الشرعية لبيان الحكم الشرعي،
 | وسنزودكم بالضوابط النهائية بعد صدوره. وحتى ذلك الحين، لا يتم تحويل الأموال
 | المقيدة تلقائياً إلى الصندوق العام أو إتاحة الحوالات غير المطابقة للصرف»,
 | 15 December.
 |
 | Money a donor gave to a named family or campaign does not become the
 | association's general money, a campaign's surplus is not released, and a
 | transfer nobody claimed is not placed. All of it stays where it is, and is
 | shown held. General money the donor left to the association is placed as
 | before.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->case = publishedCase($this->region);
    $this->other = publishedCase($this->region);
    $this->treasurer = userWithRole('treasurer');
    $this->general = app(GeneralMoneyService::class);
    $this->month = app(CoverageService::class)->currentMonth();
});

function heldVerified(array $payload): Donation
{
    $donation = app(DonationService::class)->record(array_merge([
        'donor_id' => Donor::factory()->create()->id,
        'currency' => config('sanabel.currency'),
    ], $payload));

    return app(DonationService::class)->verify($donation, test()->treasurer->id)->fresh();
}

it('holds what a family’s gift leaves over its month, and still places general money', function () {
    $short = app(CoverageService::class)->remainingNeed($this->case);

    // Given from the family's own page, above what its month is short.
    $overGiven = heldVerified([
        'amount' => $short + 7_000,
        'transaction_ref' => 'TRF-476-FAM',
        'beneficiary_id' => $this->case->id,
    ]);

    // Money the donor left to the association.
    $general = heldVerified(['amount' => 20_000, 'transaction_ref' => 'TRF-476-GEN']);

    expect($this->general->remaining($overGiven))->toBe(7_000)
        ->and($this->general->placeable($overGiven))->toBeFalse()
        ->and($this->general->placeable($general))->toBeTrue();

    // Not placed on another family, and not on a campaign either.
    expect(fn () => $this->general->allocate($overGiven, $this->other, 7_000, $this->month, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'));

    // Still visible, beside the balance and not in it.
    expect($this->general->undistributed()->pluck('id')->all())->toContain($overGiven->id, $general->id)
        ->and($this->general->balance())->toBe(20_000)
        ->and($this->general->heldBalance())->toBe(7_000);

    $this->general->allocate($general, $this->other, 5_000, $this->month, $this->treasurer);

    expect($this->general->remaining($general))->toBe(15_000)
        ->and($this->general->remaining($overGiven))->toBe(7_000);
});

it('does not place a transfer recorded from the unknown donor', function () {
    // What T-435's two hands record from a statement line nobody claimed.
    $unmatched = heldVerified([
        'donor_id' => Donor::unknown()->id,
        'amount' => 30_000,
        'transaction_ref' => 'TRF-476-UNK',
        'designation' => 'general',
    ]);

    expect($this->general->placeable($unmatched))->toBeFalse()
        ->and($this->general->heldBalance())->toBe(30_000)
        ->and($this->general->balance())->toBe(0);

    $campaign = Campaign::factory()->create([
        'status' => 'active',
        'is_published' => true,
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
    ]);

    expect(fn () => $this->general->allocate($unmatched, $this->case, 10_000, $this->month, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'))
        ->and(fn () => $this->general->allocateToCampaign($unmatched, $campaign, 10_000))
        ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'));

    expect($this->general->remaining($unmatched))->toBe(30_000);
});

it('keeps a finished campaign’s surplus on the campaign', function () {
    $campaign = Campaign::factory()->create([
        'status' => 'active',
        'is_published' => true,
        'goal_amount' => 500_000,
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
    ]);

    // Pledged through the basket: earmarked for the campaign.
    $donor = Donor::factory()->create();
    $baskets = app(BasketService::class);
    $basket = $baskets->currentFor($donor);
    $baskets->addCampaign($basket, $campaign, 40_000);
    $baskets->reserve($basket);
    $pledge = heldVerified([
        'donor_id' => $donor->id,
        'amount' => 40_000,
        'transaction_ref' => 'TRF-476-CAMP',
        'basket_id' => $basket->id,
    ]);

    $campaign->forceFill(['status' => 'completed'])->save();

    expect($this->general->campaignSurplus($campaign))->toBe(40_000);

    expect(fn () => $this->general->releaseCampaignSurplus($campaign, userWithRole('executive_director')))
        ->toThrow(RuntimeException::class, __('sanabel.campaign.release_held'));

    // Nothing moved: the campaign still holds it, the pledge is not general money.
    expect($this->general->campaignSurplus($campaign))->toBe(40_000)
        ->and($campaign->fresh()->collectedAmount())->toBe(40_000)
        ->and($this->general->remaining($pledge))->toBe(0)
        ->and($this->general->balance())->toBe(0);
});

it('shows held money on the general money screen, marked and not offered', function () {
    $unmatched = heldVerified([
        'donor_id' => Donor::unknown()->id,
        'amount' => 30_000,
        'transaction_ref' => 'TRF-476-SCR',
        'designation' => 'general',
    ]);

    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $page = Livewire\Livewire::test(AllocateGeneralMoney::class);

    $page->assertSee('TRF-476-SCR')
        ->assertSee(__('sanabel.general.held'))
        ->assertSee(__('sanabel.general.held_help'))
        ->assertDontSee('select('.$unmatched->id.')');

    // Called by hand, it opens nothing.
    $page->call('select', $unmatched->id)->assertSet('donationId', null);
});

it('is on unless the association lifts it, and the technical account cannot lift it', function () {
    expect(GeneralMoneyService::shariaHold())->toBeTrue();

    $this->actingAs(userWithRole('admin'));
    expect(ManageSettings::maySwitch(GeneralMoneyService::SHARIA_HOLD))->toBeFalse();

    $this->actingAs(userWithRole('executive_director'));
    expect(ManageSettings::maySwitch(GeneralMoneyService::SHARIA_HOLD))->toBeTrue();

    // Lifted, the paths T-370, T-434 and T-435 built are as they were.
    Setting::put('sharia_hold', false);

    $unmatched = heldVerified([
        'donor_id' => Donor::unknown()->id,
        'amount' => 30_000,
        'transaction_ref' => 'TRF-476-OFF',
        'designation' => 'general',
    ]);

    expect($this->general->placeable($unmatched))->toBeTrue()
        ->and($this->general->heldBalance())->toBe(0);
});

it('pays nothing out of an unmatched transfer placed on a family or a door before the hold', function () {
    // Placed while the hold was off, as T-435 and T-370 allowed.
    Setting::put('sharia_hold', false);

    $unmatched = heldVerified([
        'donor_id' => Donor::unknown()->id,
        'amount' => 30_000,
        'transaction_ref' => 'TRF-476-OLD',
        'designation' => 'general',
    ]);

    $onFamily = $this->general->allocate($unmatched, $this->case, 10_000, $this->month, $this->treasurer);

    $door = Campaign::factory()->create([
        'status' => 'active',
        'is_published' => true,
        'beneficiary_id' => null,
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
    ]);
    $this->general->allocateToCampaign($unmatched, $door, 20_000);

    expect($this->general->doorBalance($door))->toBe(20_000);

    // The hold is on again.
    Setting::put('sharia_hold', true);

    // A payment to the family does not draw on it.
    $line = app(DisbursementService::class)
        ->confirm($this->case, 5_000, userWithRole('case_officer'));

    expect(DisbursementFunding::where('disbursement_id', $line->id)->exists())->toBeFalse()
        ->and((int) $onFamily->fresh()->drawn_amount)->toBe(0);

    // And the door does not place it.
    expect($this->general->doorBalance($door))->toBe(0)
        ->and(fn () => $this->general->allocateFromDoor($door, $this->other, 5_000, $this->month, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.general.exceeds_door'));
});

it('still places a family’s own gift on that family, and offers only that family', function () {
    $short = app(CoverageService::class)->remainingNeed($this->case);

    $overGiven = heldVerified([
        'amount' => $short + 7_000,
        'transaction_ref' => 'TRF-476-OWN',
        'beneficiary_id' => $this->case->id,
    ]);

    // Not on another family.
    expect(fn () => $this->general->allocate($overGiven, $this->other, 7_000, $this->month, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'));

    // On its own family, another month: what its donor gave it for.
    $this->general->allocate($overGiven, $this->case, 3_000, $this->month->copy()->addMonth(), $this->treasurer);

    expect($this->general->remaining($overGiven))->toBe(4_000);

    // On the screen: offered on its own file, and the form names that file only.
    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire\Livewire::test(AllocateGeneralMoney::class)
        ->assertSee('select('.$overGiven->id.')')
        ->assertSee(__('sanabel.general.choose_own_family', ['file' => $this->case->file_number]))
        ->call('select', $overGiven->id)
        ->assertSet('donationId', $overGiven->id)
        ->assertSee(__('sanabel.general.own_family_only'))
        ->assertDontSee($this->other->file_number);
});

/** A label as Filament's select writes it into the page's JSON. */
function asSelectOption(string $label): string
{
    return str_replace('\\', '\\\\', trim(json_encode($label), '"'));
}

it('still places a campaign’s own money on that campaign, and offers only that campaign', function () {
    $own = Campaign::factory()->create([
        'status' => 'active', 'is_published' => true, 'title_ar' => 'حملة صاحبه',
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
    ]);
    $another = Campaign::factory()->create([
        'status' => 'active', 'is_published' => true, 'title_ar' => 'حملة أخرى',
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
    ]);

    // A transfer for the campaign confirmed before T-367 placed it (T-371).
    $forCampaign = Donation::factory()->create([
        'amount' => 25_000,
        'transaction_ref' => 'TRF-476-CMP',
        'designation' => 'general',
        'campaign_id' => $own->id,
        'status' => 'verified',
        'verified_at' => now(),
    ]);

    expect(fn () => $this->general->allocateToCampaign($forCampaign, $another, 10_000))
        ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'));

    $this->general->allocateToCampaign($forCampaign, $own, 10_000);

    expect($this->general->remaining($forCampaign))->toBe(15_000);

    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire\Livewire::test(ListDonations::class)
        ->filterTable('status', 'verified')
        ->assertTableActionVisible('placeOnCampaign', $forCampaign)
        ->mountTableAction('placeOnCampaign', $forCampaign)
        ->assertSee(__('sanabel.general.own_campaign_only'))
        // The select carries its options as JSON in the page.
        ->assertSeeHtml(asSelectOption('حملة صاحبه'))
        ->assertDontSeeHtml(asSelectOption('حملة أخرى'));
});

it('holds a transfer that carries a gift card for a project', function () {
    $project = Campaign::factory()->create([
        'status' => 'active', 'is_published' => true,
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
    ]);

    $donation = app(DonationService::class)->record([
        'donor_id' => Donor::factory()->create()->id,
        'amount' => 50_000,
        'currency' => config('sanabel.currency'),
        'transaction_ref' => 'TRF-476-GIFT',
    ]);
    app(GiftService::class)->attach($donation, [[
        'gift_card_id' => GiftCard::factory()->create()->id,
        'campaign_id' => $project->id,
        'giver_name_ar' => 'أبو محمد',
        'recipient_name_ar' => 'أم خالد',
        'recipient_country_code' => '+963',
        'recipient_phone' => '0912345678',
        'amount' => 50_000,
        'show_amount' => true,
        'send_at' => null,
    ]]);
    app(DonationService::class)->verify($donation, $this->treasurer->id);

    // Its project's money, cut back to what was drawn as a release does
    // (T-434) before the hold: what is left reads as general money.
    DonationAllocation::where('donation_id', $donation->id)->first()
        ->forceFill(['amount' => 0])->save();

    $donation = $donation->fresh();

    expect($this->general->remaining($donation))->toBe(50_000)
        ->and($this->general->placeable($donation))->toBeFalse()
        ->and($this->general->heldBalance())->toBe(50_000)
        ->and(fn () => $this->general->allocate($donation, $this->case, 5_000, $this->month, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'));
});

it('reads what the hold needs for a page of transfers once, not once a row', function () {
    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $donorReads = function (): int {
        $count = 0;
        DB::listen(function ($query) use (&$count) {
            // One row's donor, or one row's gift cards, read on its own.
            if (preg_match('/from\s+["`]?donors["`]?\s+where\s+["`]?donors["`]?\.["`]?id["`]?\s*=/i', $query->sql)
                || preg_match('/from\s+["`]?gifts["`]?\s+where\s+["`]?gifts["`]?\.["`]?donation_id["`]?\s*=/i', $query->sql)) {
                $count++;
            }
        });

        Livewire\Livewire::test(ListDonations::class)
            ->filterTable('status', 'verified');

        return $count;
    };

    foreach (range(1, 4) as $i) {
        heldVerified(['amount' => 1_000 * $i, 'transaction_ref' => 'TRF-476-N'.$i]);
    }

    expect($donorReads())->toBe(0);
});

it('places nothing more on its own family once that file is closed', function () {
    $overGiven = heldVerified([
        'amount' => app(CoverageService::class)->remainingNeed($this->case) + 7_000,
        'transaction_ref' => 'TRF-476-CLS',
        'beneficiary_id' => $this->case->id,
    ]);

    // Closed after the gift: the file takes no more money.
    Beneficiary::withoutGlobalScopes()->whereKey($this->case->id)->update(['status' => 'closed']);
    $closed = Beneficiary::withoutGlobalScopes()->findOrFail($this->case->id);

    expect($this->general->ownFamily($overGiven->fresh()))->toBeNull()
        ->and(fn () => $this->general->allocate($overGiven, $closed, 3_000, $this->month->copy()->addMonth(), $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'));

    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire\Livewire::test(AllocateGeneralMoney::class)
        ->assertSee('TRF-476-CLS')
        ->assertSee(__('sanabel.general.held'))
        ->assertDontSee(__('sanabel.general.choose_own_family', ['file' => $this->case->file_number]))
        ->assertDontSee('select('.$overGiven->id.')')
        ->call('select', $overGiven->id)
        ->assertSet('donationId', null);
});

it('places nothing more on its own campaign once it is finished or unpublished', function () {
    $own = Campaign::factory()->create([
        'status' => 'active', 'is_published' => true, 'title_ar' => 'حملة صاحبه',
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
    ]);

    $forCampaign = Donation::factory()->create([
        'amount' => 25_000,
        'transaction_ref' => 'TRF-476-FIN',
        'designation' => 'general',
        'campaign_id' => $own->id,
        'status' => 'verified',
        'verified_at' => now(),
    ]);

    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    foreach ([['status' => 'completed'], ['status' => 'active', 'is_published' => false]] as $state) {
        $own->forceFill($state)->save();

        expect($this->general->ownCampaign($forCampaign->fresh()))->toBeNull()
            ->and(fn () => $this->general->allocateToCampaign($forCampaign, $own->fresh(), 10_000))
            ->toThrow(RuntimeException::class, __('sanabel.general.held_refused'));

        Livewire\Livewire::test(ListDonations::class)
            ->filterTable('status', 'verified')
            ->assertTableActionHidden('placeOnCampaign', $forCampaign);
    }

    expect($this->general->remaining($forCampaign))->toBe(25_000);
});

it('reads the general money screen’s donations and their files once, not once a row', function () {
    foreach (range(1, 4) as $i) {
        heldVerified([
            'amount' => app(CoverageService::class)->remainingNeed($this->case) + 1_000 * $i,
            'transaction_ref' => 'TRF-476-R'.$i,
            'beneficiary_id' => $this->case->id,
        ]);
    }
    heldVerified(['amount' => 20_000, 'transaction_ref' => 'TRF-476-RG']);

    $held = $this->general->heldBalance();
    expect($held)->toBeGreaterThan(0);

    passTwoFactor();
    $this->actingAs(userWithRole('executive_director'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $lists = $files = 0;
    DB::listen(function ($query) use (&$lists, &$files) {
        // The list of undistributed donations itself.
        if (preg_match('/from\s+["`]?donations["`]?\s+where\s+\(["`]?designation["`]?\s*=/i', $query->sql)) {
            $lists++;
        }
        // One row's family, read on its own.
        if (preg_match('/from\s+["`]?beneficiaries["`]?\s+where\s+["`]?beneficiaries["`]?\.["`]?id["`]?\s*=/i', $query->sql)) {
            $files++;
        }
    });

    Livewire\Livewire::test(AllocateGeneralMoney::class)
        ->assertSee(__('sanabel.general.choose_own_family', ['file' => $this->case->file_number]))
        ->assertViewHas('balance', 20_000)
        ->assertViewHas('held', $held);

    expect($lists)->toBe(1)
        ->and($files)->toBe(0);
});
