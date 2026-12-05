<?php

use App\Livewire\AddToBasket;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Donor;
use App\Services\CoverageService;
use App\Services\DonationService;
use App\Services\GeneralMoneyService;

use function Pest\Livewire\livewire;

/*
 | T-370 — «تأكد انه التبرع حسب الملفات او العائلات بنفس الشكل بحيث يمكن تتبعه
 | ولا يذهب لتبرع عام», 5 December.
 |
 | They were right to ask, and it was worse on the family than on the campaign.
 |
 |   The family's own page — the page a shared link lands on — pointed
 |   «تبرع الآن» at the basket without putting the family in it. A donor who
 |   followed a link about one household reached an empty basket, and whatever
 |   they gave from the donation page was general money.
 |
 |   The list sent a visitor to the donation page with nothing in the address,
 |   so the invitation was honest about everything except where the money
 |   went.
 |
 | What is held below is the path a donor actually walks, and the seven ways
 | the credit could be wrong. A family's month is capped where a campaign's
 | goal is not: a campaign may overshoot and says so in its own surplus
 | policy, a family's month cannot be more than answered.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->case = publishedCase($this->region);
    $this->treasurer = userWithRole('treasurer');
    $this->short = app(CoverageService::class)->remainingNeed($this->case);

    // The fixture is worth nothing to this file if the family is not short.
    expect($this->short)->toBeGreaterThan(1000);
});

function giveForFile(?int $caseId, ?int $amount = null, string $ref = 'TRF-FILE'): Donation
{
    $page = livewire(App\Livewire\GeneralDonation::class);

    if ($caseId !== null) {
        $page->set('beneficiaryId', $caseId);
    }

    $page->set('amount', $amount ?? 5_000)
        ->set('transactionRef', $ref)
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    return Donation::where('transaction_ref', $ref)->sole();
}

it('moves the family’s bar when a visitor gives to the file they opened', function () {
    $donation = giveForFile($this->case->getKey(), 5_000);

    // Nothing moves before the association confirms the transfer (rule 5).
    expect(app(CoverageService::class)->confirmedForMonth($this->case))->toBe(0);

    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(app(CoverageService::class)->confirmedForMonth($this->case))->toBe(5_000);
});

it('writes one allocation naming the family, the month, and no campaign', function () {
    $donation = giveForFile($this->case->getKey(), 5_000);
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    $allocation = DonationAllocation::where('donation_id', $donation->getKey())->sole();

    expect($allocation->beneficiary_id)->toBe($this->case->getKey())
        ->and($allocation->campaign_id)->toBeNull()
        ->and($allocation->amount)->toBe(5_000)
        ->and($allocation->coverage_month->format('Y-m'))
        ->toBe(app(CoverageService::class)->currentMonth()->format('Y-m'));
});

it('leaves ordinary general giving exactly as it was', function () {
    // Most of this page's traffic names no file, and that money is the
    // association's to place at its discretion.
    $donation = giveForFile(null, 5_000, 'TRF-PLAIN');
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(DonationAllocation::where('donation_id', $donation->getKey())->count())->toBe(0)
        ->and(app(CoverageService::class)->confirmedForMonth($this->case))->toBe(0);
});

it('never credits a family more than its month is short', function () {
    // T-201's ceiling, on this path too. What is over it stays general money
    // and shows up where general money is placed, rather than reading as a
    // family six hundred per cent covered.
    $donation = giveForFile($this->case->getKey(), $this->short + 7_000, 'TRF-OVER');
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    $allocation = DonationAllocation::where('donation_id', $donation->getKey())->sole();

    expect($allocation->amount)->toBe($this->short)
        ->and(app(GeneralMoneyService::class)->remaining($donation->fresh()))->toBe(7_000);
});

it('takes the money back out of the family when the donation is reversed', function () {
    $donation = giveForFile($this->case->getKey(), 5_000);
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(app(CoverageService::class)->confirmedForMonth($this->case))->toBe(5_000);

    // Rule 5 — a verified donation is never edited; a correction is a linked
    // reversal, and what it reverses stops counting.
    app(DonationService::class)->reverse($donation->fresh(), $this->treasurer->getKey(), 'خطأ في الرقم');

    expect(app(CoverageService::class)->confirmedForMonth($this->case))->toBe(0);
});

it('counts a gift to a file once, not twice', function () {
    $donation = giveForFile($this->case->getKey(), 5_000, 'TRF-ONCE');
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(DonationAllocation::where('donation_id', $donation->getKey())->count())->toBe(1);
});

/*
 | What the address carries, and what it refuses to carry.
 */

it('carries the file from the address a visitor arrives at', function () {
    $this->get(route('donate.general', ['case' => $this->case->file_number]))
        ->assertOk()
        ->assertSee($this->case->file_number)
        ->assertSee(__('sanabel.donate_to.family_help'));
});

it('says nothing about a family on ordinary general giving', function () {
    $this->get(route('donate.general'))
        ->assertOk()
        ->assertDontSee($this->case->file_number)
        ->assertSee(__('sanabel.public.general_donation_body'));
});

it('carries no file that was never published', function () {
    $this->case->update(['status' => 'draft']);

    // The page still takes the donation, as general money, and says nothing
    // about a file a visitor was never shown.
    $this->get(route('donate.general', ['case' => $this->case->file_number]))
        ->assertOk()
        ->assertDontSee(__('sanabel.donate_to.family_help'))
        ->assertDontSee($this->case->file_number);
});

it('carries no file whose month is already answered', function () {
    // Funded through this very path, which is the honest way to arrange it.
    $donation = giveForFile($this->case->getKey(), $this->short, 'TRF-FULL');
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    $page = $this->get(route('donate.general', ['case' => $this->case->file_number]))->assertOk();

    // The page still takes money, as general money, and promises no bar it
    // cannot move.
    $page->assertDontSee(__('sanabel.donate_to.family_help'));
});

it('refuses a file id a donor edited into the form', function () {
    // The property travels to the browser and back, so what returns is the
    // donor's to change. An unpublished file is resolved again and dropped.
    $hidden = publishedCase($this->region);
    $hidden->update(['status' => 'draft']);

    $donation = giveForFile($hidden->getKey(), 5_000, 'TRF-EDITED');
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect($donation->fresh()->beneficiary_id)->toBeNull()
        ->and(DonationAllocation::where('donation_id', $donation->getKey())->count())->toBe(0);
});

/*
 | And the three buttons that start the path, each with the right reader.
 */

it('puts the family in the basket for a donor on the family’s own page', function () {
    $donor = userWithRole('donor');
    Donor::create(['user_id' => $donor->getKey(), 'name_ar' => 'متبرع', 'email' => 'd@example.test']);

    $this->actingAs($donor)
        ->get(route('opportunity', $this->case->file_number))
        ->assertOk()
        ->assertSeeLivewire(AddToBasket::class);
});

it('sends a signed-in account that is not a donor to the file’s own donation address', function () {
    // The account that raised this: «حسابي هو حساب مدير انا عملته».
    $html = $this->actingAs(userWithRole('admin'))
        ->get(route('opportunity', $this->case->file_number))
        ->assertOk()
        ->getContent();

    expect($html)->toContain(route('donate.general', ['case' => $this->case->file_number]))
        ->and($html)->toContain(__('sanabel.public.donation_is_tracked_family'));
});

it('sends a visitor to the same address, and invites them to sign in', function () {
    $html = $this->get(route('opportunity', $this->case->file_number))
        ->assertOk()
        ->getContent();

    expect($html)->toContain(route('donate.general', ['case' => $this->case->file_number]))
        ->and($html)->toContain(__('sanabel.public.earmark_needs_account'));
});

it('offers a household’s own account neither of them', function () {
    // T-220 — «حساب عيلة وبدها تتبرع؟ هاد الخيار مرفوض وغير ممكن». It used
    // to fall through to the visitor's invitation.
    $family = userWithRole('beneficiary');
    $this->case->forceFill(['user_id' => $family->getKey()])->save();

    $html = $this->actingAs($family)
        ->get(route('opportunity', $this->case->file_number))
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain(route('donate.general', ['case' => $this->case->file_number]));

    $this->actingAs($family)
        ->get(route('opportunity', $this->case->file_number))
        ->assertDontSeeLivewire(AddToBasket::class);
});

it('carries the file from the list’s invitation too', function () {
    $html = $this->get(route('cases.browse'))->assertOk()->getContent();

    expect($html)->toContain(route('donate.general', ['case' => $this->case->file_number]));
});
