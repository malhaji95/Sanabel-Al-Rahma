<?php

use App\Livewire\GeneralDonation;
use App\Models\Donation;
use App\Models\Setting;
use App\Services\Features;

use function Pest\Livewire\livewire;

/*
 | T-409 — «موضوع التبرع السريع ممكن تضيفه على الصفحة الرئيسية», 12 December.
 |
 | The screen T-108 built — two fields and no sign-in — put where a visitor
 | already is rather than one click away.
 |
 | What is held below: it is the same component and not a copy of one, so the
 | wallet, the duplicate refusal and the receipt are that screen's; the page
 | still says once what it is, because a page has one first heading; and a
 | door the association closes closes this band with it.
 */

beforeEach(function () {
    seedCore();
});

it('puts the quick donation on the front page itself', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee(__('sanabel.public.general_donation'))
        ->assertSee(__('sanabel.public.general_donation_short'))
        // The form, not a link to it: the reference box is on the page.
        ->assertSee(__('sanabel.donation.transaction_ref'));
});

it('still says once what the page is', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1);
});

it('takes a donation from the band without leaving the page', function () {
    livewire(GeneralDonation::class, ['showHeading' => false])
        ->set('amount', 5_000)
        ->set('transactionRef', 'TRF-HOME-BAND')
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    $donation = Donation::where('transaction_ref', 'TRF-HOME-BAND')->sole();

    // General money: no family, no campaign, awaiting the treasurer (rule 5).
    expect($donation->amount)->toBe(5_000)
        ->and($donation->status)->not->toBe('verified');
});

it('refuses a reference somebody already used, as the screen does', function () {
    // Hard rule 1 — the band is the same component, so it refuses the same
    // things and with the same message.
    livewire(GeneralDonation::class, ['showHeading' => false])
        ->set('amount', 1_000)
        ->set('transactionRef', 'TRF-HOME-TWICE')
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    livewire(GeneralDonation::class, ['showHeading' => false])
        ->set('amount', 1_000)
        ->set('transactionRef', 'TRF-HOME-TWICE')
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 568')
        ->call('record');

    expect(Donation::where('transaction_ref', 'TRF-HOME-TWICE')->count())->toBe(1);
});

it('closes with the door, not only the heading', function () {
    // Open first, so this test can tell a closed door from a missing band.
    $this->get('/')
        ->assertOk()
        ->assertSee(__('sanabel.public.general_donation_short'))
        ->assertSee(__('sanabel.donation.transaction_ref'));

    Setting::put(Features::key('general_donation'), false);

    $this->get('/')
        ->assertOk()
        ->assertDontSee(__('sanabel.public.general_donation_short'))
        ->assertDontSee(__('sanabel.donation.transaction_ref'));
});

it('keeps its own heading on its own page', function () {
    // Off on the front page, on where the screen stands alone.
    $this->get(route('donate.general'))
        ->assertOk()
        ->assertSee(__('sanabel.public.general_donation_body'));
});
