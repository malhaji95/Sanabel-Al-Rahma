<?php

/*
 | T-462 — «بالنسبه للهدايا … تاكد منها: الاسم مايجي في البطاقة», 15 December.
 |
 | Every design the association sent leaves a blank for the recipient's name,
 | «إلى الغالي: ____». The names were printed in a sentence under the picture
 | and the blank itself arrived empty — on the card, in the download and in
 | the preview on the gift page.
 */

use App\Livewire\GiveAgift;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\Gift;
use App\Models\GiftCard;
use App\Services\GiftService;
use Database\Seeders\GiftCardSeeder;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->design = GiftCard::factory()->create(['name_slot' => 'box']);
});

function issuedGiftOn(GiftCard $design, array $overrides = []): Gift
{
    $donation = Donation::factory()->create([
        'donor_id' => Donor::factory()->create()->id,
        'amount' => 5000,
        'status' => 'pending',
        'route' => 'platform',
    ]);

    $gift = app(GiftService::class)->attach($donation, [array_merge([
        'gift_card_id' => $design->id,
        'campaign_id' => null,
        'giver_name_ar' => 'أبو محمد',
        'recipient_name_ar' => 'فاطمة محمد',
        'recipient_country_code' => '+963',
        'recipient_phone' => '0912345678',
        'show_amount' => true,
        'amount' => 5000,
        'send_at' => null,
    ], $overrides)])->first();

    $gift->forceFill(['status' => 'issued', 'issued_at' => now()])->save();

    return $gift;
}

/** The text of the one element written over the artwork, or null. */
function nameOverTheArt(string $html): ?string
{
    return preg_match('/<span data-name-slot[^>]*>(.*?)<\/span>/su', $html, $m) ? $m[1] : null;
}

it('writes the recipient in the design’s blank on the card, and the download carries it, only where there is a blank', function () {
    $gift = issuedGiftOn($this->design);

    $html = $this->get(route('gift.card', ['token' => $gift->token]))->assertOk()->getContent();

    expect(nameOverTheArt($html))->toBe('فاطمة محمد');

    // The download is drawn in the browser from this payload.
    preg_match('/<script type="application\/json" id="gift-data">(.*?)<\/script>/s', $html, $m);
    $data = json_decode($m[1], true);

    expect($data['recipient'])->toBe('فاطمة محمد')
        ->and($data['slot'])->toMatchArray(config('sanabel.gift_name_slots.box'))
        // Only the name goes over the art: never the giver's number, nor the recipient's.
        ->and($html)->not->toContain('0912345678');

    // A design with no blank gets nothing written over it; the names stay
    // in the sentence under the picture.
    $plain = issuedGiftOn(GiftCard::factory()->create(['name_slot' => null]));

    $html = $this->get(route('gift.card', ['token' => $plain->token]))
        ->assertOk()
        ->assertSee(__('sanabel.gift.card_line', ['giver' => 'أبو محمد', 'recipient' => 'فاطمة محمد']))
        ->getContent();

    expect(nameOverTheArt($html))->toBeNull();
});

/*
 | T-464 — the name has to land on the blank whether or not the stylesheet was
 | rebuilt: classes first used in T-462 (the centring, the «…») are not in a
 | bundle built before it, and the name then hung off the blank's corner. So
 | the placement is all in the inline style, and that style is fixed CSS and
 | numbers — the name is never written into it.
 */
it('places the name by its own style, not by classes a stale stylesheet lacks', function () {
    $gift = issuedGiftOn($this->design, ['recipient_name_ar' => 'فاطمة محمد']);

    $pages = [
        $this->get(route('gift.card', ['token' => $gift->token]))->assertOk()->getContent(),
        Livewire::test(GiveAgift::class)
            ->set('cards.0.gift_card_id', $this->design->id)
            ->set('cards.0.recipient_name_ar', 'فاطمة محمد')
            ->call('previewFilled', 0)
            ->html(),
    ];

    foreach ($pages as $html) {
        preg_match('/<span data-name-slot[^>]*>/su', $html, $tag);
        preg_match('/class="([^"]*)"/', $tag[0], $class);
        preg_match('/style="([^"]*)"/', $tag[0], $style);

        expect($class[1])->not->toContain('translate')
            ->and($class[1])->not->toContain('text-ellipsis')
            ->and($style[1])->toContain('transform:translate(-50%,-50%);')
            ->and($style[1])->toContain('overflow:hidden;text-overflow:ellipsis;white-space:nowrap;')
            ->and($style[1])->toMatch('/^[a-z0-9:;%.,()#\- ]+$/')
            ->and($style[1])->not->toContain('فاطمة');
    }
});

it('escapes a name over the artwork like any other text', function () {
    $gift = issuedGiftOn($this->design, ['recipient_name_ar' => '<b>ليلى</b>']);

    $html = $this->get(route('gift.card', ['token' => $gift->token]))->assertOk()->getContent();

    expect(nameOverTheArt($html))->toBe('&lt;b&gt;ليلى&lt;/b&gt;')
        ->and($html)->not->toContain('<b>ليلى</b>');
});

it('writes the name in the blank on the preview the giver opens', function () {
    $html = Livewire::test(GiveAgift::class)
        ->set('cards.0.gift_card_id', $this->design->id)
        ->set('cards.0.giver_name_ar', 'محمد الحاج')
        ->set('cards.0.recipient_name_ar', 'أمّ خالد')
        ->call('previewFilled', 0)
        ->html();

    expect(nameOverTheArt($html))->toBe('أمّ خالد');
});

it('draws a long name smaller rather than over the artwork', function () {
    $short = $this->design->nameSlot('ليلى');
    $long = $this->design->nameSlot(str_repeat('عبد الرحمن ', 5));

    expect($short['size'])->toBe(config('sanabel.gift_name_slots.box.size'))
        ->and($long['size'])->toBeLessThan($short['size'])
        ->and($long['size'])->toBeGreaterThanOrEqual($short['size'] / 2)
        ->and($this->design->nameSlot('  '))->toBeNull();
});

it('knows where the blank is on every design the association sent', function () {
    $this->seed(GiftCardSeeder::class);

    $memorial = GiftCard::where('name_ar', 'صدقة عن روح أبي')->first();
    $occasion = GiftCard::where('name_ar', 'لأنك تستحق أجمل العطاء')->first();

    expect($memorial->name_slot)->toBe('line')
        ->and($occasion->name_slot)->toBe('box')
        ->and(GiftCard::where('image_path', 'like', 'images/gift-cards/%')->whereNull('name_slot')->count())->toBe(0)
        ->and(GiftCard::where('name_slot', 'line')->count())->toBe(5);
});
