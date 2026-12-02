<?php

/*
 | T-334 — four asks of the gift page, 2 December:
 |
 |   «مفتاح الدولة يكون Dropdown menu مع خيار البحث من كافة الدول»
 |   «لازم عند الاختيار يكون في border واضح اكتر انه تم اختيار البطاقة»
 |   «لازم يكون في زر لمعاينة البطاقة حتى يتمكن الزائر من مشاهدتها قبل الاختيار»
 |   «لازم يكون في خيار معاينة بعد كتابة معلومات البطاقة»
 */

use App\Livewire\GiveAgift;
use App\Models\GiftCard;
use App\Services\CallingCodes;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    // The page draws nothing to choose from until the association has
    // published a design, and says so instead.
    $this->design = GiftCard::factory()->create(['name_ar' => 'تصميم العيد']);
});

it('offers every country, named in Arabic and sorted as Arabic', function () {
    $codes = app(CallingCodes::class)->all();

    expect(count($codes))->toBeGreaterThan(200);

    // The names come from intl, so none of them is a bare two-letter code.
    foreach ($codes as $row) {
        expect($row['name'])->not->toBe($row['iso'])
            ->and($row['dial'])->toMatch('/^\+\d{1,4}$/');
    }

    $byIso = collect($codes)->keyBy('iso');

    expect($byIso['SY']['dial'])->toBe('+963')
        ->and($byIso['SY']['name'])->toBe('سوريا')
        ->and($byIso['TR']['dial'])->toBe('+90')
        ->and($byIso['SA']['dial'])->toBe('+966');

    /*
     | Sorted by a reader's order, not by bytes. «آيسلندا» begins with a
     | letter that sorts after «ا» in UTF-8 and before it in Arabic, so a
     | plain strcmp would bury it near the end.
     */
    $names = array_column($codes, 'name');
    expect($names[0])->toBe('آيسلندا');
});

it('names a code only when one country owns it', function () {
    $codes = app(CallingCodes::class);

    expect($codes->soleCountryFor('+963'))->toBe('سوريا')
        // +1 is two dozen countries; naming it after one would be a guess.
        ->and($codes->soleCountryFor('+1'))->toBeNull()
        ->and($codes->soleCountryFor('+000'))->toBeNull();
});

it('draws the country menu with its search, and not a bare box', function () {
    $html = Livewire::test(GiveAgift::class)->html();

    /*
     | The names reach the page inside a JSON attribute, where json_encode
     | has already written them as \uXXXX — so this looks for what is
     | actually in the markup, not for the Arabic as a reader sees it.
     */
    expect($html)
        ->toContain(__('sanabel.gift.country_search'))
        // Rendered once for the page, not once per card.
        ->toContain('countries:')
        ->toContain('+963')
        ->toContain('role="listbox"')
        // And the old bare text box is gone.
        ->not->toContain('id="gift-key-0" type="text"');
});

it('says which card is chosen in more ways than a border', function () {
    $html = Livewire::test(GiveAgift::class)
        ->set('cards.0.gift_card_id', $this->design->id)
        ->html();

    expect($html)->toContain('aria-checked="true"')
        // A ring a reader can see, where a one-pixel border was the whole signal.
        ->toContain('ring-4');
});

it('offers a look at a card before it is chosen', function () {
    Livewire::test(GiveAgift::class)->assertSee(__('sanabel.gift.card_preview'));
});

it('shows the card as it will arrive, with the names just typed', function () {
    Livewire::test(GiveAgift::class)
        ->set('cards.0.gift_card_id', $this->design->id)
        ->set('cards.0.giver_name_ar', 'محمد الحاج')
        ->set('cards.0.recipient_name_ar', 'أمّ خالد')
        ->call('previewFilled', 0)
        ->assertSet('previewCard', 0)
        ->assertSee(__('sanabel.gift.preview_filled'))
        ->assertSee(__('sanabel.gift.card_line', [
            'giver' => 'محمد الحاج',
            'recipient' => 'أمّ خالد',
        ]))
        ->call('closePreview')
        ->assertSet('previewCard', null);
});

it('refuses to preview a card that is not there', function () {
    Livewire::test(GiveAgift::class)
        ->call('previewFilled', 7)
        ->assertSet('previewCard', null);
});

it('keeps the recipient number off the preview, as it is kept off the card', function () {
    $html = Livewire::test(GiveAgift::class)
        ->set('cards.0.gift_card_id', $this->design->id)
        ->set('cards.0.recipient_phone', '0999123456')
        ->set('cards.0.recipient_name_ar', 'أمّ خالد')
        ->call('previewFilled', 0)
        ->html();

    // The number is in the form, so it is on the page; what matters is that
    // the card face itself does not carry it.
    $face = str($html)->after(__('sanabel.gift.preview_filled'))->toString();

    expect($face)->not->toContain('0999123456');
});
