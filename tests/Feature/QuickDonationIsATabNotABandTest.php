<?php

use App\Models\Setting;
use App\Services\Features;

/*
 | T-415 — «التبرع السريع يكون بهالشكل وليس على الواجهة مباشر بل انما زر متل
 | floating button», 13 December, with a picture of a tab held to the screen's
 | edge: its name and a plus.
 |
 | It undoes T-409, which had put the whole quick-donation form on the front
 | page. The association wants the door on every page, not the room on one.
 | And the door used to wait for 400 pixels of scrolling and hide on
 | telephones so as not to land on the bar at the foot; half way down the
 | edge it lands on nothing, so it is there from the first screen, everywhere.
 */

beforeEach(function () {
    seedCore();
});

/** The tab's own anchor tag, so a test reads its classes and not the page's. */
function quickDonateTab(string $html): ?string
{
    return preg_match('/<a[^>]*data-quick-donate-tab[^>]*>/', $html, $m) ? $m[0] : null;
}

it('no longer puts the donation form on the front page', function () {
    $home = $this->get('/')->assertOk()->getContent();

    // The form's own field, which only the embedded form ever drew there.
    expect($home)->not->toContain(__('sanabel.donation.transaction_ref'))
        ->not->toContain('id="quick-donate"');
});

it('puts a tab on the edge of the page that opens the quick donation', function () {
    $home = $this->get('/')->assertOk()->getContent();
    $tab = quickDonateTab($home);

    expect($tab)->not->toBeNull()
        ->toContain('href="'.route('donate.general').'"')
        // Held to the start edge (the right, in Arabic), half way down.
        ->toContain('start-0')
        ->toContain('top-1/2')
        ->toContain('fixed');

    expect($home)->toContain(__('sanabel.public.donate_sticky'));
});

it('is there from the first screen and on every size', function () {
    $tab = quickDonateTab($this->get('/')->assertOk()->getContent());

    // No scroll gate and no class that hides it on a telephone.
    expect($tab)->not->toContain('x-show')
        ->not->toMatch('/(^|\s|")hidden(\s|")/');
});

it('is on the other public pages too', function () {
    expect(quickDonateTab($this->get(route('cases.browse'))->assertOk()->getContent()))
        ->not->toBeNull();
});

it('is not drawn on the page it leads to', function () {
    expect(quickDonateTab($this->get(route('donate.general'))->assertOk()->getContent()))
        ->toBeNull();
});

it('closes with the door', function () {
    Setting::put(Features::key('general_donation'), false);

    expect(quickDonateTab($this->get('/')->assertOk()->getContent()))->toBeNull();
});

it('leaves the quick-donation page whole, heading included', function () {
    $this->get(route('donate.general'))
        ->assertOk()
        ->assertSee(__('sanabel.public.general_donation'))
        ->assertSee(__('sanabel.public.general_donation_body'));
});
