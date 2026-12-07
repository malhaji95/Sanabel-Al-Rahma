<?php

use App\Services\GiftService;
use App\Services\Money;

/*
 | T-379 — «بالهدايا العملة القديمة لازم الجديدة والمبالغ 500 1000 2500
 | 5000», 7 December.
 |
 | They were right, and the fault was ours rather than a missing setting.
 | T-136 put «ليرة سورية جديدة» beside every figure on the site on 28
 | October. The gift page's four ready amounts stayed where they were —
 | fifty thousand, a hundred thousand, two hundred and fifty, five hundred —
 | which are the magnitudes of the lira that was replaced.
 |
 | So the page wrote the new currency's name over the old currency's numbers,
 | and a donor pressing the smallest button was offering a hundred times what
 | they thought.
 */

beforeEach(function () {
    seedCore();
});

it('offers the four amounts the association asked for', function () {
    expect(GiftService::amounts())->toBe([500, 1000, 2500, 5000]);
});

it('names the new currency, which is what these numbers are', function () {
    // The two have to agree. The whole defect was that they did not.
    expect(Money::label())->toContain('جديدة');
});

it('keeps every offered amount in the range a new lira is counted in', function () {
    /*
     | A guard against the quiet return of an old-currency figure: nothing
     | here reaches five figures. If the association ever wants one it will
     | come through the setting below and this test will be the conversation.
     */
    foreach (GiftService::amounts() as $amount) {
        expect($amount)->toBeLessThan(10_000, "«{$amount}» reads as the old lira");
    }
});

it('still lets the association move them without a release', function () {
    App\Models\Setting::put('gift_amounts', [750, 1500]);

    expect(GiftService::amounts())->toBe([750, 1500]);
});
