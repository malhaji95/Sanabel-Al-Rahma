<?php

use App\Livewire\BrowseCases;
use App\Livewire\BrowseSponsorships;
use App\Models\Campaign;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 | T-483 — «ضروري نحتاج امكانية البحث برقم الملف في الحالات و الكفالات،
 | و الفزعات», 15 December, with a telephone's picture of a card reading
 | «رقم الملف SWA-0051».
 |
 | One box on each of the three pages. The whole number answers exactly;
 | digits alone, in any of the three scripts, answer the file whose number
 | ends in them. And it searches only what the page already shows: a file a
 | donor may not see answers exactly as a number nobody holds.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    Cache::flush();

    $this->file = publishedCase($this->region, attributes: ['file_number' => 'SWA-0051']);
    $this->other = publishedCase($this->region, attributes: ['file_number' => 'SWA-0052']);
    // Ends in «51» only as part of a longer number.
    $this->longer = publishedCase($this->region, attributes: ['file_number' => 'SWA-0151']);
});

function t483Sponsored($region, string $number, array $classifications)
{
    $case = publishedCase($region, attributes: ['file_number' => $number]);
    $case->forceFill(['case_classifications' => $classifications])->save();

    return $case->refresh();
}

function t483Campaign(array $attributes = []): Campaign
{
    return Campaign::factory()->create(array_merge([
        'beneficiary_id' => null,
        'goal_amount' => 100_000,
        'status' => 'active',
        'is_published' => true,
        'surplus_policy_text_ar' => 'يوجه الفائض لفزعة مماثلة.',
    ], $attributes));
}

// --- الحالات -------------------------------------------------------------

it('finds a case by its whole number, whatever the case and spaces', function (string $typed) {
    Livewire::withQueryParams(['file' => $typed])
        ->test(BrowseCases::class)
        ->assertSee('SWA-0051')
        ->assertDontSee('SWA-0052')
        ->assertDontSee('SWA-0151');
})->with(['SWA-0051', ' swa-0051 ', 'SWA - 0051', 'SWA 0051', 'swa0051', 'SWA–0051']);

it('finds a case by its digits alone, in Latin, Arabic and Persian digits', function (string $typed) {
    Livewire::withQueryParams(['file' => $typed])
        ->test(BrowseCases::class)
        ->assertSee('SWA-0051')
        ->assertDontSee('SWA-0052')
        ->assertDontSee('SWA-0151');
})->with(['51', '0051', '٥١', '۰۰۵۱']);

it('gives one answer for a hidden file and for a number nobody holds', function () {
    publishedCase($this->region, attributes: ['file_number' => 'SWA-0060', 'status' => 'verified']);

    foreach (['SWA-0060', '60', 'SWA-9999'] as $typed) {
        Livewire::withQueryParams(['file' => $typed])
            ->test(BrowseCases::class)
            ->assertSee(__('sanabel.public.file_search_none'))
            ->assertDontSee('SWA-0060')
            ->assertDontSee('SWA-0051');
    }
});

it('narrows whatever the filters already chose', function () {
    $elsewhere = regionWithRates();

    Livewire::withQueryParams(['file' => '51', 'regionId' => $elsewhere->id])
        ->test(BrowseCases::class)
        ->assertSee(__('sanabel.public.file_search_none'))
        ->assertDontSee('SWA-0051');

    Livewire::withQueryParams(['file' => '51', 'regionId' => $this->region->id])
        ->test(BrowseCases::class)
        ->assertSee('SWA-0051');

    Livewire::withQueryParams(['file' => '51', 'supportType' => 'one_time'])
        ->test(BrowseCases::class)
        ->assertDontSee('SWA-0051');
});

it('keeps the search in the address and shows the whole list without one', function () {
    // With the list's cache on, as it is live (T-87).
    config(['sanabel.public_list_cache_seconds' => 60]);

    Livewire::test(BrowseCases::class)
        ->assertSee('SWA-0051')
        ->assertSee('SWA-0052')
        ->set('file', '٥٢')
        ->assertSet('file', '٥٢')
        ->assertDontSee('SWA-0051')
        ->assertSee('SWA-0052')
        ->set('file', '')
        ->assertSee('SWA-0051');

    // The cached whole list does not answer a search, nor the search the list.
    Livewire::withQueryParams(['file' => '52'])
        ->test(BrowseCases::class)
        ->assertDontSee('SWA-0051');
});

// --- الكفالات ------------------------------------------------------------

it('finds a sponsorship by its number and its digits', function (string $typed) {
    t483Sponsored($this->region, 'SWA-0071', ['orphan']);
    t483Sponsored($this->region, 'SWA-0073', ['widowed']);

    Livewire::withQueryParams(['file' => $typed])
        ->test(BrowseSponsorships::class)
        ->assertSee('SWA-0071')
        ->assertDontSee('SWA-0073');
})->with(['SWA-0071', '71', '٧١']);

it('does not find on the sponsorships page a file that page does not show', function () {
    t483Sponsored($this->region, 'SWA-0071', ['orphan']);
    // «فقير» is no kind of sponsorship, so the file is on /cases only.
    t483Sponsored($this->region, 'SWA-0072', ['poor']);

    Livewire::withQueryParams(['file' => 'SWA-0072'])
        ->test(BrowseSponsorships::class)
        ->assertSee(__('sanabel.public.file_search_none'))
        ->assertDontSee('SWA-0072');
});

it('narrows the door a donor chose on the sponsorships page', function () {
    t483Sponsored($this->region, 'SWA-0071', ['orphan']);
    t483Sponsored($this->region, 'SWA-0073', ['widowed']);

    Livewire::withQueryParams(['file' => '71', 'kind' => 'widowed'])
        ->test(BrowseSponsorships::class)
        ->assertSee(__('sanabel.public.file_search_none'))
        ->assertDontSee('SWA-0071');

    Livewire::withQueryParams(['file' => '71', 'kind' => 'orphan'])
        ->test(BrowseSponsorships::class)
        ->assertSee('SWA-0071');
});

// --- الفزعات -------------------------------------------------------------

it('finds a campaign by its family’s number and digits', function (string $typed) {
    t483Campaign(['beneficiary_id' => $this->file->id, 'title_ar' => 'فزعة الأسرة الأولى', 'reference_no' => 'SWB-0901']);
    t483Campaign(['beneficiary_id' => $this->other->id, 'title_ar' => 'فزعة الأسرة الثانية', 'reference_no' => 'SWB-0902']);

    $this->get(route('campaigns.public', ['file' => $typed]))
        ->assertOk()
        ->assertSee('فزعة الأسرة الأولى')
        ->assertDontSee('فزعة الأسرة الثانية')
        ->assertSee('value="'.e($typed).'"', false);
})->with(['SWA-0051', 'swa-0051', '51', '٥١']);

it('finds a campaign by its own number, the «رقم الملف» on its card', function (string $typed) {
    t483Campaign(['title_ar' => 'فزعة عامة للشتاء', 'reference_no' => 'SWB-0090']);
    t483Campaign(['title_ar' => 'فزعة عامة أخرى', 'reference_no' => 'SWB-0091']);

    $this->get(route('campaigns.public', ['file' => $typed]))
        ->assertOk()
        ->assertSee('فزعة عامة للشتاء')
        ->assertDontSee('فزعة عامة أخرى');
})->with(['SWB-0090', 'swb - 0090', '90', '٩٠']);

it('never answers a family’s number with a general campaign', function () {
    t483Campaign(['title_ar' => 'فزعة عامة للشتاء', 'reference_no' => 'SWB-0090']);

    foreach (['SWA-0051', '51', 'SWA-0090'] as $typed) {
        $this->get(route('campaigns.public', ['file' => $typed]))
            ->assertOk()
            ->assertDontSee('فزعة عامة للشتاء')
            ->assertSee(__('sanabel.public.file_search_none'));
    }

    // And without a search it is on the list as always.
    $this->get(route('campaigns.public'))->assertSee('فزعة عامة للشتاء');
});

it('gives one answer for a campaign whose family is hidden and for a number nobody holds', function () {
    $hidden = publishedCase($this->region, attributes: ['file_number' => 'SWA-0082', 'status' => 'verified']);
    t483Campaign(['beneficiary_id' => $hidden->id, 'title_ar' => 'فزعة أسرة غير منشورة', 'reference_no' => 'SWB-0903']);

    foreach (['SWA-0082', '82', 'SWA-9999'] as $typed) {
        $this->get(route('campaigns.public', ['file' => $typed]))
            ->assertOk()
            ->assertSee(__('sanabel.public.file_search_none'))
            ->assertDontSee('فزعة أسرة غير منشورة');
    }
});

it('does not find an unpublished campaign by its own number', function () {
    t483Campaign(['title_ar' => 'فزعة لم تنشر', 'reference_no' => 'SWB-0904', 'is_published' => false]);

    $this->get(route('campaigns.public', ['file' => 'SWB-0904']))
        ->assertOk()
        ->assertSee(__('sanabel.public.file_search_none'))
        ->assertDontSee('فزعة لم تنشر');
});

it('finds no campaign by its family’s number while the switch keeps that number off its card', function () {
    t483Campaign(['beneficiary_id' => $this->file->id, 'title_ar' => 'فزعة الأسرة الأولى', 'reference_no' => 'SWB-0901']);
    Setting::put('show_monthly_funding_on_campaign', false);

    $this->get(route('campaigns.public', ['file' => '51']))
        ->assertOk()
        ->assertDontSee('فزعة الأسرة الأولى')
        ->assertSee(__('sanabel.public.file_search_none'));

    // Its own number is on its card whatever the switch says.
    $this->get(route('campaigns.public', ['file' => 'SWB-0901']))
        ->assertSee('فزعة الأسرة الأولى');
});
