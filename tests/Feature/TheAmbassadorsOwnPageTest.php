<?php

use App\Livewire\AmbassadorPage;
use App\Models\Ambassador;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Services\DonationService;
use Livewire\Livewire;

/*
 | T-365 — the ambassador's own page: their link, its code, and what it
 | brought.
 |
 | T-486 — stage two put the points on it (V4.1 interface أ), and the rule
 | that stays is «لا تفاصيل دفع فردية للسفير اطلاقا». An ambassador is told how
 | many people gave through their link and what they gave together. Who they
 | are, what each gave and when are not theirs — and a figure below three
 | donors is a sentence about one of them, so it is withheld rather than shown.
 */

beforeEach(function () {
    seedCore();

    $this->person = userWithRole('donor');
    $this->ambassador = Ambassador::create([
        'user_id' => $this->person->getKey(),
        'charter_version' => 'v1',
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ]);
    $this->ambassador->update(['status' => Ambassador::ACTIVE, 'activated_at' => now()]);
});

/** Confirmed donations brought in by this ambassador's link, one donor each. */
function bringThroughTheLink(int $howMany): void
{
    foreach (range(1, $howMany) as $i) {
        $donor = Donor::create(['name_ar' => 'متبرع رقم '.$i, 'email' => "giver{$i}@example.test"]);

        $donation = app(DonationService::class)->record([
            'donor_id' => $donor->getKey(),
            'amount' => 10_000,
            'transaction_ref' => 'TRF-PAGE-'.$i,
            'route' => 'platform',
        ]);

        DonationAssignment::create([
            'donation_id' => $donation->getKey(),
            'kind' => DonationAssignment::AMBASSADOR,
            'subject_type' => Ambassador::class,
            'subject_id' => test()->ambassador->getKey(),
        ]);

        app(DonationService::class)->verify($donation, null);
    }
}

/** The page as this ambassador sees it. Signed in before it is mounted: the
 *  component refuses a stranger while it renders, so a late actingAs is a
 *  404 rather than a test. */
function theAmbassadorsPage()
{
    return Livewire::actingAs(test()->person)->test(AmbassadorPage::class);
}

it('shows an ambassador their own link and its square', function () {
    theAmbassadorsPage()
        ->assertSuccessful()
        ->assertSee(route('ambassador.link', ['code' => $this->ambassador->code]))
        ->assertSee('<svg', escape: false);
});

it('opens to nobody who is not one', function () {
    $this->actingAs(userWithRole('donor'))
        ->get('/portal/ambassador')
        ->assertNotFound();
});

it('keeps a household out of it the way it keeps them out of the basket', function () {
    $family = userWithRole('beneficiary');

    $this->actingAs($family)->get('/portal/ambassador')->assertRedirect(route('family.portal'));
});

it('says plainly when the link has reached nobody yet', function () {
    /*
     | Withheld and empty are not the same thing. A new ambassador who has
     | reached nobody used to be shown the rule about small numbers, and read
     | it as figures being kept from them.
     */
    theAmbassadorsPage()
        ->assertSee(__('sanabel.ambassador.none_yet'))
        ->assertDontSee(__('sanabel.ambassador.too_few', ['count' => AmbassadorPage::FEWEST_SHOWN]));
});

it('withholds a count that is about one person', function () {
    bringThroughTheLink(2);

    // «two donors gave» is a sentence about what one of them gave.
    $page = theAmbassadorsPage();

    expect($page->viewData('donors'))->toBeNull()
        ->and($page->viewData('giving'))->toBeNull();

    $page->assertSee(__('sanabel.ambassador.too_few', ['count' => AmbassadorPage::FEWEST_SHOWN]))
        ->assertDontSee('20,000')
        // Two people reached is not nobody reached.
        ->assertDontSee(__('sanabel.ambassador.none_yet'));
});

it('shows the count once there are enough of them', function () {
    bringThroughTheLink(4);

    $page = theAmbassadorsPage();

    expect($page->viewData('donors'))->toBe(4)
        ->and($page->viewData('giving'))->toBe(40_000);

    $page->assertSee('40,000')
        ->assertDontSee(__('sanabel.ambassador.too_few', ['count' => AmbassadorPage::FEWEST_SHOWN]));
});

it('counts a donor who gave three times as one donor, and withholds their total', function () {
    // The count is of people reached, which is what an ambassador does.
    $donor = Donor::create(['name_ar' => 'متبرع متكرر', 'email' => 'twice@example.test']);

    foreach (['A', 'B', 'C'] as $n) {
        $donation = app(DonationService::class)->record([
            'donor_id' => $donor->getKey(),
            'amount' => 10_000,
            'transaction_ref' => 'TRF-TWICE-'.$n,
            'route' => 'platform',
        ]);

        DonationAssignment::create([
            'donation_id' => $donation->getKey(),
            'kind' => DonationAssignment::AMBASSADOR,
            'subject_type' => Ambassador::class,
            'subject_id' => $this->ambassador->getKey(),
        ]);

        app(DonationService::class)->verify($donation, null);
    }

    $page = theAmbassadorsPage();

    // One donor is below the floor: their count and what they gave together
    // are both a sentence about one person.
    expect($page->viewData('donors'))->toBeNull()
        ->and($page->viewData('giving'))->toBeNull();
    $page->assertDontSee('30,000');
});

it('credits nothing another ambassador brought', function () {
    $other = Ambassador::create([
        'user_id' => userWithRole('donor')->getKey(),
        'charter_version' => 'v1',
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ]);

    $donor = Donor::create(['name_ar' => 'متبرع غيره', 'email' => 'other@example.test']);
    $donation = app(DonationService::class)->record([
        'donor_id' => $donor->getKey(),
        'amount' => 10_000,
        'transaction_ref' => 'TRF-OTHER',
        'route' => 'platform',
    ]);

    DonationAssignment::create([
        'donation_id' => $donation->getKey(),
        'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Ambassador::class,
        'subject_id' => $other->getKey(),
    ]);

    expect(theAmbassadorsPage()->viewData('donors'))->toBeNull()
        ->and(theAmbassadorsPage()->viewData('giving'))->toBeNull();
});

it('never names a donor, an amount or a date', function () {
    bringThroughTheLink(4);

    $html = theAmbassadorsPage()->html();

    foreach (['متبرع رقم 1', 'giver1@example.test', '10,000', 'TRF-PAGE-1'] as $private) {
        expect($html)->not->toContain($private);
    }
});

it('carries no payment detail and no donor identity, in its code as on its screen', function () {
    /*
     | T-486 — the stage-one guard said «no points», because there was no
     | rule behind one. There is now (V4.1 §09, §11), so the guard becomes
     | the rule that stays: nothing on this page reads who a donor is or a
     | single payment's details.
     */
    $source = file_get_contents(resource_path('views/livewire/ambassador-page.blade.php'))
        .file_get_contents(app_path('Livewire/AmbassadorPage.php'));

    $code = preg_replace(['~/\*.*?\*/~s', '~\{\{--.*?--\}\}~s', '~//[^\n]*~'], '', $source);

    foreach (['name_ar', 'email', 'phone', 'wallet', 'transaction_ref', 'receipt', 'verified_at', "'amount'"] as $private) {
        expect($code)->not->toContain($private);
    }
});

it('tells a suspended ambassador where they stand', function () {
    $this->ambassador->update([
        'status' => Ambassador::SUSPENDED,
        'suspended_at' => now(),
        'suspend_reason_ar' => 'بانتظار مراجعة',
    ]);

    // Rather than a page that quietly shows nothing and leaves them guessing.
    theAmbassadorsPage()
        ->assertSee(__('sanabel.ambassador.status_suspended'))
        ->assertSee('بانتظار مراجعة');
});

it('puts the page one tap away in the account menu', function () {
    // A page nothing links to is a page nobody opens, and the link and its
    // square are the whole of what an ambassador does.
    $this->actingAs($this->person)->get(route('home'))->assertOk()
        ->assertSee(__('sanabel.ambassador.my_page'));
});

it('offers that row to nobody else', function () {
    /*
     | Its own test rather than the second half of the one above: signing a
     | second account in within one test invalidates the session the first
     | request established, and the page that comes back is the sign-in page,
     | which would pass an assertDontSee for the wrong reason entirely.
     */
    $this->actingAs(userWithRole('donor'))->get(route('home'))->assertOk()
        ->assertDontSee(__('sanabel.ambassador.my_page'));
});
