<?php

use App\Models\Donation;
use App\Models\Donor;
use App\Models\GiftCard;
use App\Models\Setting;
use App\Services\DonationService;
use App\Services\GiftService;

/*
 | T-439 — the footer's licence line, approved by the association word for
 | word:
 |
 | «مؤسسة سنابل الوفاء الخيرية، مرخّصة بموجب قرار الإشهار رقم (3100/ت/ر/ق)
 | بتاريخ 30/10/2026، الصادر عن وزارة الشؤون الاجتماعية والعمل في الجمهورية
 | العربية السورية.»
 |
 | The sentence is held here verbatim on purpose: it is theirs, and a page
 | that drifts from it by one letter is the failure this file exists to catch.
 */
const APPROVED_LICENCE_LINE = 'مؤسسة سنابل الوفاء الخيرية، مرخّصة بموجب قرار الإشهار رقم (3100/ت/ر/ق) بتاريخ 30/10/2026، الصادر عن وزارة الشؤون الاجتماعية والعمل في الجمهورية العربية السورية.';

beforeEach(function () {
    seedCore();
});

function licenceMigration(): object
{
    return require database_path('migrations/2026_12_14_030000_the_licence_number_as_the_association_spells_it.php');
}

/** The settings row as the database holds it, read past the request cache. */
function storedLicenceNo(): mixed
{
    Setting::forgetLoaded();

    return Setting::value('association_licence_no');
}

it('closes every page with the sentence the association approved, word for word', function () {
    $html = $this->get('/')->assertOk()->getContent();

    // Read as a person reads it: the isolating tags around each value are
    // markup, not words.
    expect(preg_replace('/\s+/u', ' ', strip_tags($html)))->toContain(APPROVED_LICENCE_LINE);
});

it('isolates the number so it keeps its own reading order inside the sentence', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('(<bdi class="whitespace-nowrap">3100/ت/ر/ق</bdi>)')
        ->toContain('<bdi>30/10/2026</bdi>');
});

it('reads the date from the settings screen like the name and the number', function () {
    Setting::put('association_licence_date', '01/02/2027');

    $text = strip_tags($this->get('/')->assertOk()->getContent());

    expect($text)->toContain('بتاريخ 01/02/2027،')
        ->not->toContain('بتاريخ 30/10/2026،');
});

// T-439 review — the sentence is drawn whenever there is a number to state;
// a blank field changes the sentence, it does not hide it.
it('states the licence under the brand name when the legal name is blank', function () {
    Setting::put('association_legal_name', '');

    $text = preg_replace('/\s+/u', ' ', strip_tags($this->get('/')->assertOk()->getContent()));

    expect($text)->toContain(__('sanabel.public.licence_line', [
        'name' => __('sanabel.app_name'),
        'licence' => '3100/ت/ر/ق',
        'date' => '30/10/2026',
    ]));
});

it('drops only the date from the sentence when the date is blank', function () {
    Setting::put('association_licence_date', '');

    $text = preg_replace('/\s+/u', ' ', strip_tags($this->get('/')->assertOk()->getContent()));

    expect($text)
        ->toContain('مؤسسة سنابل الوفاء الخيرية، مرخّصة بموجب قرار الإشهار رقم (3100/ت/ر/ق)، الصادر عن وزارة الشؤون الاجتماعية والعمل في الجمهورية العربية السورية.')
        ->not->toContain('بتاريخ');
});

it('moves a database that still holds the old spelling to the approved one', function () {
    Setting::put('association_licence_no', 'ت ر/ق/3100');

    licenceMigration()->up();

    expect(storedLicenceNo())->toBe('3100/ت/ر/ق');
});

it('leaves a number the association typed for itself alone', function (string $typed) {
    Setting::put('association_licence_no', $typed);

    licenceMigration()->up();

    expect(storedLicenceNo())->toBe($typed);
})->with([
    'a different number' => ['999/س'],
    // Not exactly the seeded spelling, so somebody typed it.
    'the old spelling with a space' => ['ت ر/ق/3100 '],
]);

it('prints the approved number on the gift card and on the receipt', function () {
    $donation = Donation::factory()->create([
        'donor_id' => Donor::factory()->create()->id,
        'amount' => 100000,
        'status' => 'pending',
        'route' => 'platform',
    ]);

    $gift = app(GiftService::class)->attach($donation, [[
        'gift_card_id' => GiftCard::factory()->create()->id,
        'campaign_id' => null,
        'giver_name_ar' => 'أبو محمد',
        'recipient_name_ar' => 'أم خالد',
        'recipient_country_code' => '+963',
        'recipient_phone' => '0912345678',
        'show_amount' => true,
        'amount' => 100000,
        'send_at' => null,
    ]])->first();

    app(DonationService::class)->verify($donation, userWithRole('finance')->id);

    foreach ([
        route('gift.card', ['token' => $gift->token]),
        route('donation.receipt', ['token' => $donation->fresh()->receipt_token]),
    ] as $url) {
        // T-439 review — in the page's own box, not only in the footer every
        // page shares, and right to left as the association spells it.
        $this->get($url)
            ->assertOk()
            ->assertSee(__('sanabel.gift.licence_no'))
            ->assertSee('<p dir="auto" class="tabular">3100/ت/ر/ق</p>', escape: false)
            ->assertDontSee('ت ر/ق/3100');
    }
});
