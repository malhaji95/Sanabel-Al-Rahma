<?php

use App\Livewire\GiveAgift;
use App\Models\GiftCard;

use function Pest\Livewire\livewire;

/*
 | T-381 — «عند اختيار إهداء عام، تظهر بطاقات الإهداء العام فقط, وعند اختيار
 | إهداء خاص، تظهر بطاقات الإهداء الخاص فقط», 8 December.
 |
 | «الهدف إنه ما نشتت المستخدم بعرض جميع البطاقات».
 |
 | The page could not do it. A card carried a name, a picture, a publication
 | switch and an order, and nothing that said which kind of gift it is for —
 | so every card was drawn whichever kind was chosen.
 |
 | Three values and not two, because the twelve cards already written are
 | occasions («تقبل الله طاعتك», «صدقة عن روح أبي») and none of them is about
 | a project. Defaulting them to «عام» would have emptied the project list the
 | day this shipped.
 */

beforeEach(function () {
    seedCore();
    GiftCard::query()->forceDelete();

    $this->both = GiftCard::create(['name_ar' => 'تصلح للاثنين', 'kind' => GiftCard::BOTH, 'is_published' => true, 'sort_order' => 1]);
    $this->onlyGeneral = GiftCard::create(['name_ar' => 'للعام وحده', 'kind' => GiftCard::GENERAL, 'is_published' => true, 'sort_order' => 2]);
    $this->onlyProject = GiftCard::create(['name_ar' => 'للمشروع وحده', 'kind' => GiftCard::PROJECT, 'is_published' => true, 'sort_order' => 3]);
});

it('shows a general gift the general cards and not the project ones', function () {
    livewire(GiveAgift::class)
        ->set('cards.0.kind', 'general')
        ->assertSee('تصلح للاثنين')
        ->assertSee('للعام وحده')
        ->assertDontSee('للمشروع وحده');
});

it('shows a project gift the project cards and not the general ones', function () {
    livewire(GiveAgift::class)
        ->set('cards.0.kind', 'project')
        ->assertSee('تصلح للاثنين')
        ->assertSee('للمشروع وحده')
        ->assertDontSee('للعام وحده');
});

it('forgets the card that was chosen before the switch', function () {
    // «وإلغاء الاختيار السابق». A card chosen under one kind may not be
    // offered under the other, and holding its id means holding a design the
    // giver can no longer see.
    livewire(GiveAgift::class)
        ->set('cards.0.kind', 'general')
        ->set('cards.0.gift_card_id', $this->onlyGeneral->id)
        ->set('cards.0.kind', 'project')
        ->assertSet('cards.0.gift_card_id', null);
});

it('drops the project a giver picked when they go back to a general gift', function () {
    livewire(GiveAgift::class)
        ->set('cards.0.kind', 'project')
        ->set('cards.0.campaign_id', 7)
        ->set('cards.0.kind', 'general')
        ->assertSet('cards.0.campaign_id', null);
});

it('keeps the project while the gift is still aimed at one', function () {
    // Switching to the kind you are already on must not wipe the answer.
    livewire(GiveAgift::class)
        ->set('cards.0.kind', 'project')
        ->set('cards.0.campaign_id', 7)
        ->set('cards.0.kind', 'project')
        ->assertSet('cards.0.campaign_id', 7);
});

it('says so plainly when no card suits the kind chosen', function () {
    $this->onlyProject->forceFill(['is_published' => false])->save();
    $this->both->forceFill(['is_published' => false])->save();

    livewire(GiveAgift::class)
        ->set('cards.0.kind', 'project')
        ->assertSee(__('sanabel.gift.no_cards_for_kind'));
});

it('leaves every card already written showing in both lists', function () {
    /*
     | The default the column ships with. The association marks the ones that
     | belong to a project from the screen they already edit cards on, and
     | until they do nothing on the page changes.
     */
    // Read back from the database and not from the instance that wrote it:
    // the default is the column's, so the model in hand has never heard of
    // it. The first version of this test asked the stale instance and was
    // told no.
    $written = GiftCard::create(['name_ar' => 'بطاقة قديمة', 'is_published' => true, 'sort_order' => 9])->fresh();

    expect($written->kind)->toBe(GiftCard::BOTH)
        ->and($written->suits('general'))->toBeTrue()
        ->and($written->suits('project'))->toBeTrue();
});
