<?php

use App\Filament\Resources\MediaKitItemResource\Pages\ListMediaKitItems;
use App\Livewire\AmbassadorPage;
use App\Models\Ambassador;
use App\Models\MediaKitItem;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 | T-373 — «المكتبة الاعلامية», the last of the ambassador's first stage.
 |
 | The association writes the post once and every ambassador shares the same
 | words. Without it each of them writes their own about a family they have
 | never met, and the association learns what was said after it was said.
 |
 | The shelf changes nothing about what an ambassador may see of the money:
 | the rules of T-365 are held here again, because a new section on a page is
 | exactly how a page quietly starts saying more than it should.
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

function shelfItem(array $attributes = []): MediaKitItem
{
    return MediaKitItem::create(array_merge([
        'title_ar' => 'منشور الشتاء',
        'body_ar' => "ساعدنا ندفّي عشرين أسرة\nكل مبلغ يوصل",
        'link' => 'https://example.test/campaigns',
        'is_published' => true,
    ], $attributes));
}

function theShelfOn(): string
{
    return Livewire::actingAs(test()->person)->test(AmbassadorPage::class)->html();
}

it('hands the ambassador the words the association wrote', function () {
    shelfItem();

    $html = theShelfOn();

    expect($html)->toContain('منشور الشتاء')
        ->and($html)->toContain('ساعدنا ندفّي عشرين أسرة');
});

it('keeps the line breaks the association typed', function () {
    // A post's line breaks are part of the post, and a copied paragraph that
    // arrives as one run-on line is not the post they wrote.
    shelfItem();

    expect(theShelfOn())->toContain('whitespace-pre-line');
});

it('hands over nothing that is not published', function () {
    shelfItem(['title_ar' => 'مسودة لم تُنشر', 'is_published' => false]);

    expect(theShelfOn())->not->toContain('مسودة لم تُنشر');
});

it('shows them in the order the association chose, not the newest first', function () {
    shelfItem(['title_ar' => 'الثاني', 'sort_order' => 2]);
    shelfItem(['title_ar' => 'الأول', 'sort_order' => 1]);

    $html = theShelfOn();

    expect(strpos($html, 'الأول'))->toBeLessThan(strpos($html, 'الثاني'));
});

it('says plainly that the credit follows their own link', function () {
    /*
     | The one thing an ambassador has to know: the tag of T-364 fires on
     | `/s/{code}` and on nothing else, so a post's own destination shared by
     | itself brings them no credit at all.
     */
    shelfItem();

    expect(theShelfOn())->toContain(__('sanabel.media_kit.share_your_own_link'));
});

it('draws no shelf at all when the association has written nothing', function () {
    // Rather than an empty heading over a blank strip of page.
    expect(theShelfOn())->not->toContain(__('sanabel.media_kit.lead'));
});

it('still tells the ambassador nothing about anybody s payment', function () {
    // T-365's rule, held again now that the page has a second section on it.
    shelfItem(['body_ar' => 'نص عادي']);

    expect(theShelfOn())->toContain(__('sanabel.ambassador.no_payment_details'));
});

it('opens the shelf to nobody who is not an ambassador', function () {
    shelfItem();

    $this->actingAs(userWithRole('donor'))->get('/portal/ambassador')->assertNotFound();
});

/*
 | And the association's own side of it.
 */

it('lets the fundraising desk write one', function () {
    passTwoFactor();
    $officer = userWithRole('executive_director');
    $this->actingAs($officer);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    shelfItem();

    Livewire::test(ListMediaKitItems::class)->assertSuccessful()->assertSee('منشور الشتاء');
});

it('keeps a desk that may not manage campaigns out of it', function () {
    passTwoFactor();
    $this->actingAs(userWithRole('accountant'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    expect(App\Filament\Resources\MediaKitItemResource::canAccess())->toBeFalse();
});

it('never hard-deletes a post that was shared', function () {
    // Rule 3. Unpublishing is how a post stops being shared; it stays
    // readable to whoever asks what was said last winter.
    $item = shelfItem();
    $officer = userWithRole('executive_director');

    expect($officer->can('delete', $item))->toBeFalse()
        ->and($officer->can('forceDelete', $item))->toBeFalse();
});

it('records who wrote it', function () {
    $officer = userWithRole('executive_director');
    $this->actingAs($officer);

    expect(shelfItem()->fresh()->created_by)->toBe($officer->getKey());
});
