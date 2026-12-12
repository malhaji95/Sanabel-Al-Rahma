<?php

use App\Livewire\GeneralDonation;
use App\Models\Donation;
use App\Services\CoverageService;
use App\Services\DonationService;
use Livewire\Livewire;

use function Pest\Livewire\livewire;

/*
 | T-405 — «ماعم يظهر, مبلغ التبرع مثلا اللي يحتاج, يتبرع بمبلغ اقل وينتقل
 | لحاله ثانيه», 12 December, filmed.
 |
 | The card showed the remainder. The button beside it brought a visitor to
 | the donation page, and the page named the file, named its month, and then
 | asked for an amount with an empty box and the figure nowhere on the screen.
 |
 | A signed-in donor never saw this: the basket box has offered the remainder
 | since T-78. The guest — the one reader who cannot look it up again — was
 | asked to remember a number from the previous screen.
 |
 | What is held below: the box arrives filled, the figure is said in words,
 | the stage is preferred over the whole month exactly as the basket prefers
 | it, lowering the number is honoured, and nothing is offered where nothing
 | is carried.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->case = publishedCase($this->region);
    $this->treasurer = userWithRole('treasurer');

    // The whole month, with no stage set anywhere above this file.
    $this->region->update(['funding_target_percent' => null]);
    $this->short = app(CoverageService::class)->remainingNeed($this->case);

    expect($this->short)->toBeGreaterThan(1000);
});

it('fills the box with what the file still needs', function () {
    $this->withoutExceptionHandling();

    Livewire::withQueryParams(['case' => $this->case->file_number])
        ->test(GeneralDonation::class)
        ->assertSet('beneficiaryId', $this->case->getKey())
        ->assertSet('amount', $this->short);
});

it('says the figure in words above the box, with its currency', function () {
    $this->get(route('donate.general', ['case' => $this->case->file_number]))
        ->assertOk()
        ->assertSee(__('sanabel.donate_to.family_remaining'))
        ->assertSee(number_format($this->short))
        ->assertSee(__('sanabel.donate_to.amount_prefilled'));
});

it('offers the stage being funded now, not the whole month', function () {
    // The association funds thirty per cent of the need first (T-78), and the
    // stage is what the appeal is asking for — the same figure the basket box
    // offers a signed-in donor.
    $this->region->update(['funding_target_percent' => 30]);

    $stage = app(CoverageService::class)->targetRemaining($this->case);

    expect($stage)->toBeGreaterThan(0)->toBeLessThan($this->short);

    Livewire::withQueryParams(['case' => $this->case->file_number])
        ->test(GeneralDonation::class)
        ->assertSet('amount', $stage);
});

it('lets a donor lower the figure, and records what they lowered it to', function () {
    $page = Livewire::withQueryParams(['case' => $this->case->file_number])
        ->test(GeneralDonation::class)
        ->assertSet('amount', $this->short);

    $page->set('amount', 1_000)
        ->set('transactionRef', 'TRF-T405-LOWER')
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    $donation = Donation::where('transaction_ref', 'TRF-T405-LOWER')->sole();

    expect($donation->amount)->toBe(1_000);

    // And the family's bar moves by the lowered figure once the transfer is
    // confirmed, so the family is still the one credited (T-370).
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(app(CoverageService::class)->confirmedForMonth($this->case))->toBe(1_000);
});

it('offers nothing on ordinary general giving', function () {
    livewire(GeneralDonation::class)
        ->assertSet('beneficiaryId', null)
        ->assertSet('amount', null);

    $this->get(route('donate.general'))
        ->assertOk()
        ->assertDontSee(__('sanabel.donate_to.family_remaining'));
});

it('offers nothing for a file whose month is already answered', function () {
    $page = Livewire::withQueryParams(['case' => $this->case->file_number])
        ->test(GeneralDonation::class);

    $page->set('transactionRef', 'TRF-T405-FULL')
        ->set('name', 'أبو محمد')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    app(DonationService::class)->verify(
        Donation::where('transaction_ref', 'TRF-T405-FULL')->sole(),
        $this->treasurer->getKey(),
    );

    // The file is no longer carried at all, so the page takes general money
    // and promises no bar it cannot move.
    Livewire::withQueryParams(['case' => $this->case->file_number])
        ->test(GeneralDonation::class)
        ->assertSet('beneficiaryId', null)
        ->assertSet('amount', null);

    $this->get(route('donate.general', ['case' => $this->case->file_number]))
        ->assertOk()
        ->assertDontSee(__('sanabel.donate_to.family_remaining'));
});
