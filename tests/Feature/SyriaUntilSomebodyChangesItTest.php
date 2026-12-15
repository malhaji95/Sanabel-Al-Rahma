<?php

use App\Livewire\GeneralDonation;
use App\Livewire\GiveAgift;
use App\Models\Donor;
use App\Models\GiftCard;
use App\Models\Setting;
use Livewire\Livewire;

/*
 | T-461 — «مفتاح الدولة في الاهداء والتبرع لازم يكون تلقائيا سوريا الا في حال
 | تغييره», 15 December, filmed on the live site.
 |
 | T-368 had the phone field write «+963 » into an empty box from the
 | browser. On the donation and gift forms the box is bound with
 | `wire:model`, and Livewire set it straight back to the component's empty
 | property — so the donor saw «+», typed a Syrian mobile, and was told
 | «مفتاح الدولة غير معروف». The component now opens its own property on the
 | code. The rule that refuses a number with no country is untouched.
 |
 | The browser half — the box shows «+963 », and the picker still replaces it
 | — was checked in Chrome against both pages; what is held here is the half
 | that reaches the server.
 */

beforeEach(function () {
    seedCore();
    Setting::put('platform_wallet', ['number' => '0999111222', 'holder' => 'سنابل الوفاء']);
});

/** Each form a guest gives through, filled except for the telephone. */
dataset('guest forms', [
    'general donation' => [fn () => Livewire::test(GeneralDonation::class)
        ->set('amount', 25_000)],
    'gift' => [fn () => Livewire::test(GiveAgift::class)
        ->set('cards', [[
            'kind' => 'general',
            'campaign_id' => null,
            'gift_card_id' => GiftCard::factory()->create()->id,
            'card_variant' => 'a',
            'giver_name_ar' => 'أبو محمد',
            'recipient_name_ar' => 'أم خالد',
            'recipient_country_code' => '+963',
            'recipient_phone' => '0912345678',
            'amount' => 100_000,
            'show_amount' => true,
            'schedule' => false,
            'send_at' => null,
        ]])],
]);

it('opens on Syria and takes a Syrian mobile typed after it', function (Closure $form) {
    $page = $form()->assertSet('phone', '+963 ');

    // What the box holds once a donor types their number after the code
    // without touching the selector — the case filmed on 15 December.
    $page->set('phone', $page->get('phone').'997365303')
        ->set('name', 'متبرع بلا حساب')
        ->set('transactionRef', 'T461-SY-'.uniqid())
        ->call('record')
        ->assertHasNoErrors();

    $donor = Donor::where('name_ar', 'متبرع بلا حساب')->sole();

    expect($donor->phone_hash)->toBe(Donor::hashPhone('963997365303'));
})->with('guest forms');

it('keeps another country once the donor chooses it', function (Closure $form) {
    $form()->assertSet('phone', '+963 ')
        // The picker replaces the code in front of the number.
        ->set('phone', '+962 791234567')
        ->set('name', 'متبرع من الأردن')
        ->set('transactionRef', 'T461-JO-'.uniqid())
        ->call('record')
        ->assertHasNoErrors()
        ->assertSet('phone', '+962 791234567');

    $donor = Donor::where('name_ar', 'متبرع من الأردن')->sole();

    expect($donor->phone_hash)->toBe(Donor::hashPhone('962791234567'));
})->with('guest forms');

it('reads a box left on its code as no number, not as a donor called 963', function (Closure $form) {
    $form()->assertSet('phone', '+963 ')
        ->set('name', 'متبرع ترك الجوال')
        ->set('transactionRef', 'T461-NONE-'.uniqid())
        ->call('record')
        ->assertHasNoErrors();

    // Otherwise every guest who leaves the box alone becomes one donor.
    expect(Donor::where('name_ar', 'متبرع ترك الجوال')->sole()->phone_hash)->toBeNull()
        ->and(Donor::where('phone_hash', Donor::hashPhone('963'))->exists())->toBeFalse();
})->with('guest forms');
