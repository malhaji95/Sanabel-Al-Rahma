<?php

use App\Models\Donation;
use App\Models\Donor;
use App\Services\BasketService;
use App\Services\CoverageService;
use App\Services\DonationService;

/*
 | T-412 — «مثلا المبلغ الإجمالي 6000, تم التبرع بـ 3000: يجب ان يخصم من
 | المبلغ حتى قبل ما يتم التأكيد من قبل امين الصندوق. فقط هذا عند التسجيل,
 | اما الزائر ما بينخصم», 13 December.
 |
 | The first half of that has been true since the beginning: a signed-in
 | donor's money is held the moment they reserve, and `remainingNeed()`
 | subtracts the hold, so the family's «المتبقي» drops before the treasurer
 | has seen anything. The guest's does not, because a guest holds nothing —
 | which is the second half, and is also the safer rule: an anonymous claim
 | that reduced a family's published need would let anybody hide a family
 | from donors by typing a number.
 |
 | What was not true is «حتى … التأكيد». The hold ran on a clock of its own:
 | twenty-four hours from the reservation, whether or not the donor had since
 | declared the transfer. A donor who paid on Monday evening and a treasurer
 | who verified on Wednesday left the family's bar jumping back up in
 | between, inviting a second donor to fund a month that was already paid
 | for — which is the double-funding reservations exist to prevent.
 |
 | So a basket whose donor has recorded the transfer waits for the treasurer,
 | not for the clock. Nothing else about the hold changes: a basket nobody
 | paid against still lapses on time, and a rejected transfer lets go at once.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->family = publishedCase($this->region);
    $this->treasurer = userWithRole('treasurer');
    $this->need = app(CoverageService::class)->remainingNeed($this->family);

    expect($this->need)->toBeGreaterThan(6_000);
});

/** A signed-in donor who has reserved a basket against this family. */
function heldBasket(int $amount, $family)
{
    $basket = app(BasketService::class)->openFor(Donor::factory()->create());

    app(BasketService::class)->addItem($basket, $family, $amount);

    return app(BasketService::class)->reserve($basket);
}

it('takes the money off the family’s remainder the moment a donor holds it', function () {
    heldBasket(3_000, $this->family);

    expect(app(CoverageService::class)->remainingNeed($this->family))
        ->toBe($this->need - 3_000);
});

it('keeps it off while the treasurer has not looked yet', function () {
    $basket = heldBasket(3_000, $this->family);

    $donation = app(DonationService::class)->record([
        'donor_id' => $basket->donor_id,
        'basket_id' => $basket->getKey(),
        'amount' => 3_000,
        'currency' => 'SYP',
        'transaction_ref' => 'TRF-T412-WAIT',
        'method' => 'transfer',
    ]);

    expect($donation->status)->toBe('pending');

    // Two days later, with the sweeper having run all along.
    $this->travel(2)->days();
    app(BasketService::class)->releaseExpired();

    expect($basket->fresh()->status)->toBe('reserved')
        ->and(app(CoverageService::class)->remainingNeed($this->family))
        ->toBe($this->need - 3_000);
});

it('turns the hold into verified money when the treasurer confirms', function () {
    $basket = heldBasket(3_000, $this->family);

    $donation = app(DonationService::class)->record([
        'donor_id' => $basket->donor_id,
        'basket_id' => $basket->getKey(),
        'amount' => 3_000,
        'currency' => 'SYP',
        'transaction_ref' => 'TRF-T412-PAID',
        'method' => 'transfer',
    ]);

    $this->travel(2)->days();
    app(BasketService::class)->releaseExpired();

    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(app(CoverageService::class)->confirmedForMonth($this->family))->toBe(3_000)
        ->and(app(CoverageService::class)->remainingNeed($this->family))
        ->toBe($this->need - 3_000);
});

it('lets go of a basket nobody ever paid against', function () {
    $basket = heldBasket(3_000, $this->family);

    $this->travel(2)->days();
    app(BasketService::class)->releaseExpired();

    expect($basket->fresh()->status)->toBe('expired')
        ->and(app(CoverageService::class)->remainingNeed($this->family))->toBe($this->need);
});

it('lets go once the treasurer refuses the transfer', function () {
    $basket = heldBasket(3_000, $this->family);

    $donation = app(DonationService::class)->record([
        'donor_id' => $basket->donor_id,
        'basket_id' => $basket->getKey(),
        'amount' => 3_000,
        'currency' => 'SYP',
        'transaction_ref' => 'TRF-T412-NO',
        'method' => 'transfer',
    ]);

    app(DonationService::class)->reject($donation, $this->treasurer->getKey(), 'لا حوالة بهذا الرقم');

    $this->travel(2)->days();
    app(BasketService::class)->releaseExpired();

    expect($basket->fresh()->status)->toBe('expired')
        ->and(app(CoverageService::class)->remainingNeed($this->family))->toBe($this->need);
});

it('takes nothing off for a guest, who holds nothing', function () {
    // «اما الزائر ما بينخصم». A guest's quick donation is a claim awaiting
    // verification, not a hold: it moves the family's figures when the
    // treasurer confirms it and not before.
    $donation = app(DonationService::class)->record([
        'donor_id' => Donor::factory()->create()->getKey(),
        'amount' => 3_000,
        'currency' => 'SYP',
        'transaction_ref' => 'TRF-T412-GUEST',
        'method' => 'transfer',
        'designation' => 'general',
    ]);

    expect($donation->status)->toBe('pending')
        ->and(app(CoverageService::class)->remainingNeed($this->family))->toBe($this->need);
});

it('does not warn a donor whose transfer is already recorded', function () {
    $basket = heldBasket(3_000, $this->family);

    app(DonationService::class)->record([
        'donor_id' => $basket->donor_id,
        'basket_id' => $basket->getKey(),
        'amount' => 3_000,
        'currency' => 'SYP',
        'transaction_ref' => 'TRF-T412-QUIET',
        'method' => 'transfer',
    ]);

    // The hold is about to lapse by the clock, but it is not going to: the
    // donor has paid, and «حجزك على وشك الانتهاء» would be a false alarm.
    $this->travel(23)->hours();

    expect(app(BasketService::class)->warnExpiring())->toBe(0);
});
