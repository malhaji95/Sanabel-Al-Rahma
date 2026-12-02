<?php

/*
 | T-335 — «قاعدة عامة عند وجود اي خطأ بالمعلومات المدخلة من أي فورم يجب
 | اظهار رسالة خطأ واضحة مع سبب الخطأ», 2 December.
 |
 | Every form painted its own fields red and said why under each one. What
 | none of them did was say anything a person could see: the gift page is
 | three screens long, and a refusal about the second card's number was
 | written where nobody was looking. The form did nothing and said nothing,
 | which reads as broken.
 */

use App\Livewire\ContactDesk;
use App\Livewire\GeneralDonation;
use App\Livewire\GiveAgift;
use App\Models\GiftCard;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
});

it('gathers every reason at the top of the gift form', function () {
    GiftCard::factory()->create();

    $page = Livewire::test(GiveAgift::class)->call('record');

    $page->assertHasErrors()
        // The heading, and the reasons under it in the association's Arabic.
        ->assertSee(trans_choice('sanabel.forms.errors_heading', 6, ['count' => 6]))
        ->assertSee(__('validation.required', ['attribute' => __('sanabel.gift.giver')]))
        ->assertSee(__('validation.required', ['attribute' => __('sanabel.gift.recipient')]))
        ->assertSee(__('validation.required', ['attribute' => __('sanabel.donation.transaction_ref')]));
});

it('says it on the general donation form too', function () {
    Livewire::test(GeneralDonation::class)
        ->call('record')
        ->assertHasErrors()
        ->assertSee(__('validation.required', ['attribute' => __('sanabel.donation.transaction_ref')]));
});

it('and on the complaints desk', function () {
    Livewire::test(ContactDesk::class)
        // Filing a complaint with nothing filled in.
        ->call('file')
        ->assertHasErrors()
        ->assertSeeHtml('role="alert"');
});

it('says nothing at all when nothing is wrong', function () {
    GiftCard::factory()->create();

    Livewire::test(GiveAgift::class)
        ->assertDontSee(trans_choice('sanabel.forms.errors_heading', 1, ['count' => 1]))
        ->assertDontSee(trans_choice('sanabel.forms.errors_heading', 3, ['count' => 3]));
});

it('counts the reasons rather than naming a number it does not have', function () {
    expect(trans_choice('sanabel.forms.errors_heading', 1, ['count' => 1]))->toContain('هذا')
        ->and(trans_choice('sanabel.forms.errors_heading', 2, ['count' => 2]))->toContain('هذين')
        ->and(trans_choice('sanabel.forms.errors_heading', 6, ['count' => 6]))->toContain('هذه الحقول')
        // Above ten the count is said, because «هذه الحقول» stops helping.
        ->and(trans_choice('sanabel.forms.errors_heading', 14, ['count' => 14]))->toContain('14');
});

it('carries the summary on every form a visitor can submit', function () {
    $forms = [
        'add-to-basket', 'contact-desk', 'donor-basket', 'donor-portal',
        'family-portal', 'general-donation', 'give-a-gift', 'pledge-to-campaign',
    ];

    foreach ($forms as $form) {
        $source = file_get_contents(resource_path("views/livewire/{$form}.blade.php"));

        expect($source)->toContain('<x-form-errors />');
    }
});
