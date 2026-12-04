<?php

use App\Models\Ambassador;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Services\AmbassadorAttribution;
use App\Services\DonationService;

/*
 | T-364 — «الرابط الشخصي الثابت», and the mark it leaves on a donation.
 |
 | An ambassador's whole function is that somebody gave who would not
 | otherwise have been asked, and the only way this system can know that is
 | the link they shared. So a visit through `/s/{code}` is remembered, and a
 | donation recorded while it is remembered carries the tag of T-345 — one
 | tag, no amount, the money counted once.
 |
 | Most of what is held below is the four ways the count could be wrong,
 | because a count of who brought what is worth exactly what its refusals are
 | worth.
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

    $this->donor = Donor::create(['name_ar' => 'متبرع', 'email' => 'giver@example.test']);
});

function giveOnce(string $ref = 'TRF-AMB-1'): Donation
{
    return app(DonationService::class)->record([
        'donor_id' => test()->donor->getKey(),
        'amount' => 50_000,
        'transaction_ref' => $ref,
        'route' => 'platform',
    ]);
}

function broughtBy(Donation $donation): ?Ambassador
{
    $tag = DonationAssignment::where('donation_id', $donation->getKey())
        ->where('kind', DonationAssignment::AMBASSADOR)
        ->first();

    return $tag?->subject;
}

it('remembers the ambassador whose link was followed', function () {
    $this->get('/s/'.$this->ambassador->code)->assertRedirect(route('home'));

    expect(session(AmbassadorAttribution::SESSION_KEY))->toBe($this->ambassador->code);
});

it('marks the donation that followed', function () {
    $this->get('/s/'.$this->ambassador->code);

    expect(broughtBy(giveOnce())?->getKey())->toBe($this->ambassador->getKey());
});

it('marks every donation that visit brings, not only the first', function () {
    $this->get('/s/'.$this->ambassador->code);

    giveOnce('TRF-AMB-1');
    giveOnce('TRF-AMB-2');

    expect(DonationAssignment::where('kind', DonationAssignment::AMBASSADOR)->count())->toBe(2);
});

it('marks nothing when nobody sent them', function () {
    // The ordinary case: most donations come to the association directly.
    expect(broughtBy(giveOnce()))->toBeNull();
});

/*
 | The four refusals.
 */

it('takes a code nobody holds to the front page, and remembers nothing', function () {
    // Somebody mistyped a link. That is not a reason to tell a would-be donor
    // that something is broken.
    $this->get('/s/NOTACODE00')->assertRedirect(route('home'));

    expect(session(AmbassadorAttribution::SESSION_KEY))->toBeNull()
        ->and(broughtBy(giveOnce()))->toBeNull();
});

it('answers a suspended ambassador link, and credits nothing to it', function () {
    $this->ambassador->update(['status' => Ambassador::SUSPENDED, 'suspended_at' => now()]);

    // A link printed on a card does not stop existing when an account is
    // stopped; it simply brings no credit.
    $this->get('/s/'.$this->ambassador->code)->assertRedirect(route('home'));

    expect(broughtBy(giveOnce()))->toBeNull();
});

it('credits nothing to a closed one either', function () {
    $this->ambassador->update(['status' => Ambassador::CLOSED, 'closed_at' => now()]);

    $this->get('/s/'.$this->ambassador->code);

    expect(broughtBy(giveOnce()))->toBeNull();
});

it('never lets an ambassador bring their own donation', function () {
    $own = Donor::create([
        'user_id' => $this->person->getKey(),
        'name_ar' => 'السفير نفسه',
        'email' => 'self@example.test',
    ]);

    $this->actingAs($this->person);
    $this->get('/s/'.$this->ambassador->code);

    $donation = app(DonationService::class)->record([
        'donor_id' => $own->getKey(),
        'amount' => 50_000,
        'transaction_ref' => 'TRF-SELF',
        'route' => 'platform',
    ]);

    // The one case a person can arrange for themselves.
    expect(broughtBy($donation))->toBeNull();
});

it('does not credit a donation somebody recorded at the desk', function () {
    $this->get('/s/'.$this->ambassador->code);

    // A clerk's own browser is not evidence of who brought money in person.
    $this->actingAs(userWithRole('treasurer'));

    expect(broughtBy(giveOnce('TRF-DESK')))->toBeNull();
});

/*
 | And the shape of the mark itself.
 */

it('leaves one mark and no amount', function () {
    $this->get('/s/'.$this->ambassador->code);

    $donation = giveOnce();
    $tag = DonationAssignment::where('donation_id', $donation->getKey())->sole();

    // T-345 — the money is recorded once, where it always was. A tag takes
    // its own non-financial effect and never a second copy of the figure.
    expect($tag->kind)->toBe(DonationAssignment::AMBASSADOR)
        ->and(array_key_exists('amount', $tag->getAttributes()))->toBeFalse();
});

it('arrives with the donation or not at all', function () {
    $this->get('/s/'.$this->ambassador->code);

    giveOnce('TRF-DUP');

    // A repeated reference is refused by rule 1, and no orphan tag is left
    // behind by the attempt.
    try {
        giveOnce('TRF-DUP');
    } catch (Throwable) {
        // expected
    }

    expect(DonationAssignment::where('kind', DonationAssignment::AMBASSADOR)->count())->toBe(1);
});
