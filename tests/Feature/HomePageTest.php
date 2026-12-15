<?php

use App\Filament\Resources\ContentCardResource;
use App\Models\Banner;
use App\Models\Campaign;
use App\Models\ContentCard;
use App\Models\Donation;
use App\Models\Page;
use App\Models\Setting;
use App\Services\DonorCaseList;
use App\Services\RankingService;
use Database\Seeders\HomePageSeeder;
use Database\Seeders\PrivacyPolicySeeder;
use Filament\Facades\Filament;

/*
 | T-89 — the home page the association approved, and the thing that makes it
 | theirs: every band of it is rows they edit, so none of it is written in the
 | template. The tests below hold that — change a row, the page changes; take
 | a row away, the band goes with it.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    // Both, and in this order: the policy's page is its own seeder's, and the
    // home page's footer links to it.
    (new PrivacyPolicySeeder)->run();
    (new HomePageSeeder)->run();
});

it('draws every band of the page from rows the association edits', function () {
    Banner::create([
        'title_ar' => 'بيدك.. تصنع الأمل',
        'body_ar' => 'معاً نحيي حياة',
        'image' => 'images/home/hero-child.webp',
        'link' => '/cases',
        'is_published' => true,
        'sort_order' => 1,
    ]);

    $response = $this->get('/');

    $response->assertOk()
        // the hero
        ->assertSee('بيدك.. تصنع الأمل')
        // the two offers
        // T-103 — renamed on the association's own instruction of 15 October:
        // «الدفع المباشر» read as though the money went to the household
        // outside the association's books, which is the one thing it never
        // does.
        ->assertSee('تبرع سريع')
        ->assertDontSee('الدفع المباشر')
        ->assertSee('هدية')
        // the ways to give
        ->assertSee('ترميم منزل')
        ->assertSee('كفالة يتيم')
        ->assertSee('زكاة مستحقة')
        // the promises — T-327: their own artwork carries the heading and
        // the six cards, so what the page shows is the picture and what a
        // screen reader gets is its alt and the six titles under it
        ->assertSee(__('sanabel.public.principles_six'))
        ->assertSee('كرامة المحتاج أولويتنا')
        // the closing cards
        ->assertSee('الهيئة الشرعية')
        // the bar and the footer — T-232, the visitor's word was «فزعة»;
        // T-430, the association's list of 13 December writes «الفزعات»
        ->assertSee('الفزعات')
        ->assertSee('الشفافية المالية');
});

it('changes when a card changes, and loses a band when its rows go', function () {
    $tile = ContentCard::block('tile')->first();

    $tile->update(['title_ar' => 'سلة غذائية']);

    $this->get('/')->assertOk()->assertSee('سلة غذائية');

    // Unpublished is gone from the page, and still there to put back.
    ContentCard::where('block', 'advantage')->update(['is_published' => false]);

    $this->get('/')->assertOk()
        ->assertDontSee(__('sanabel.public.what_sets_us_apart'))
        ->assertDontSee('كرامة المحتاج أولويتنا');
});

it('draws a card with no artwork as its icon rather than an empty frame', function () {
    /*
     | This used to read the «كتاب» tile as it came out of the seeder,
     | because seven of the design pack's thirteen pictures never arrived
     | and half the tiles were bare. The association sent their own door
     | artwork on 4 November and answered the last of it on the 5th, so
     | every tile now has a picture and there is no bare one left to read.
     |
     | What the test is about has not changed: a card with no artwork draws
     | its icon rather than an empty frame. So it makes one, which is also
     | the state any tile is in the moment a content manager clears its
     | picture.
     */
    $tile = ContentCard::block('tile')->where('icon', 'book')->first();

    $tile->update(['image' => null]);

    expect($tile->refresh()->image)->toBeNull()
        ->and($tile->imageUrl())->toBeNull();

    // The icon's own artwork, inlined — an <img> could not take the brand
    // colour, which is why the component inlines it. T-294 — its drawing is
    // what proves it, not its <title>: that is the drawing tool's English
    // word for it and the component now strips it.
    $body = $this->get('/')->assertOk()->getContent();

    expect($body)->toContain('M12 5C8 2 3 3 2 4v16c5-2 8-1 10 1 3-2 6-3 10-1V4c-5-2-8-1-10 1v16')
        ->and($body)->not->toContain('<title>book</title>');
});

it('never puts a family photograph on the page, whatever the design shows', function () {
    /*
     | The design's case cards carry photographs of families. Rule 2 does not
     | bend for a layout: a masked card has no media, and the pictures on this
     | page belong to the ways to give — a category, not a household. The
     | design pack says the same of its own images.
     */
    $case = publishedCase($this->region);

    $body = $this->get('/')->assertOk()->getContent();

    expect($body)->not->toContain($case->first_name)
        ->and($body)->not->toContain($case->family_name)
        // Nothing on the page reaches the private media route.
        ->and($body)->not->toContain('/storage/media');
})->group('AUTH-03');

it('counts the five figures the design asks for, and counts them right', function () {
    $case = publishedCase($this->region);

    // T-441 — both are off since the strip follows the association's mockup;
    // switched on, they are still counted right.
    Setting::put('stat_families', true);
    Setting::put('stat_bands', true);

    $response = $this->get('/');

    $response->assertOk()
        ->assertSee(__('sanabel.public.stat_families'))
        ->assertSee(__('sanabel.masked.priority.critical'))
        ->assertSee(__('sanabel.masked.priority.middle'))
        ->assertSee(__('sanabel.masked.priority.low'))
        ->assertSee(__('sanabel.public.stat_covered'));

    $stats = $response->viewData('stats');

    expect($stats['families'])->toBe(1)
        // Nothing has arrived for it, so it sits in the first band.
        ->and($stats['bands']['critical'])->toBe(1)
        ->and($stats['bands']['complete'])->toBe(0)
        ->and($stats['open'])->toBe(1)
        ->and(array_sum($stats['bands']))->toBe($stats['families']);
});

it('opens a page behind every link in the footer', function () {
    // A footer of 404s is worse than a shorter footer. The four pages the
    // association has still to write are opened carrying one line that says so.
    foreach (ContentCard::block('footer_link')->get() as $link) {
        $slug = ltrim($link->link, '/');

        expect(Page::where('slug', $slug)->where('is_published', true)->exists())
            ->toBeTrue($link->title_ar.' points at /'.$slug.', and there is no such page');

        $this->get($link->link)->assertOk();
    }
});

it('sends the gift card to the gift page, now that there is one', function () {
    /*
     | This asserted the opposite and was right when it was written: the card
     | had no button because giving in somebody else's name was not a thing
     | the system did, and a button pointing somewhere approximate would have
     | been a promise it did not keep. T-241 and T-242 built the gift.
     */
    $gift = ContentCard::block('feature')->where('title_ar', 'هدية')->first();

    expect($gift->link)->toBe('/gift');

    $this->get('/')->assertOk()->assertSee('هدية');
    $this->get('/gift')->assertOk();
});

it('lets the content manager edit the page, and keeps everyone else out', function () {
    // The screen is new, and the guide for that role walks through it. A role
    // that cannot open it would make the guide a fiction — which is the kind
    // of thing the capture has caught three times now.
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    foreach (['content_manager', 'admin'] as $role) {
        $this->actingAs(userWithRole($role));

        expect(ContentCardResource::canAccess())->toBeTrue($role.' cannot open the home page screen');
    }

    // The board of trustees reads and does not touch, here as everywhere.
    $this->actingAs(userWithRole('council'));

    expect(ContentCardResource::canCreate())->toBeFalse()
        ->and(userWithRole('delegate')->can('update', ContentCard::block('tile')->first()))->toBeFalse();
})->group('AUTH-02');

it('keeps the campaigns screen with the role that holds the key to it', function () {
    /*
     | T-89 — the content manager's guide walked through the campaigns screen,
     | and the capture was answered 403. It was right to be: a campaign carries
     | a goal, a window and a surplus policy — money — and the content manager
     | holds `manage_cms` alone. The guide had been saying otherwise since the
     | guides were written.
     |
     | Pinned here rather than left to the next capture: if the association
     | later decides the content manager should run campaigns, this test is
     | what says the decision has been made rather than drifted into.
     */
    expect(userWithRole('content_manager')->can('viewAny', Campaign::class))->toBeFalse()
        ->and(userWithRole('executive_director')->can('create', Campaign::class))->toBeTrue();

    // And the guides must not promise a screen the account cannot open.
    $guides = require resource_path('training/guides.php');

    $paths = collect($guides['content_manager']['steps'])->pluck('path');

    expect($paths)->not->toContain('/admin/campaigns')
        ->and(collect($guides['executive_director']['steps'])->pluck('path'))
        ->toContain('/admin/campaigns');
})->group('AUTH-02');

it('answers a wrong address in Arabic, with a way back', function () {
    // Found on the live demo: a mistyped address met the server's own
    // «404 Not Found», in English, on a white page, with nothing to click.
    $response = $this->get('/no-such-page-at-all');

    $response->assertNotFound()
        ->assertSee(__('sanabel.errors.404_title'))
        ->assertSee(__('sanabel.errors.home'))
        // The page itself, not a bare string: right-to-left and Arabic.
        ->assertSee('dir="rtl"', false);
});

it('puts a slide in the hero out of the box', function () {
    // Also found on the live demo: nothing seeds a banner, so the first and
    // largest band of the page was simply absent there.
    //
    // T-327 — what ships is the association's own artwork, and the slide
    // named here is the first of the five their approved page carries.
    expect(Banner::where('is_published', true)->exists())->toBeTrue();

    $this->get('/')->assertOk()->assertSee('التقنية في خدمة العطاء');
});

/*
 | T-98 — what the association asked for on 15 October, after walking the demo
 | on a phone: a door to the zakat-eligible files beside the campaigns, and a
 | way to reach them.
 */

it('narrows the published list to the files a zakat payment may be spent on', function () {
    $region = regionWithRates();

    $eligible = publishedCase($region, attributes: ['zakat_category' => 'poor']);
    $notEligible = publishedCase($region);

    expect($eligible->zakat_category)->not->toBeNull()
        ->and($notEligible->zakat_category)->toBeNull();

    $ranking = app(RankingService::class);

    $all = $ranking->fundingList($eligible->support_type, withCovered: true)->pluck('beneficiary_id');
    $zakat = $ranking->fundingList($eligible->support_type, withCovered: true, zakatOnly: true)->pluck('beneficiary_id');

    expect($all)->toContain($eligible->id)
        ->and($all)->toContain($notEligible->id)
        // The judgement is the association's, recorded per file. A donor
        // paying zakat is shown only the files it may be spent on.
        ->and($zakat)->toContain($eligible->id)
        ->and($zakat)->not->toContain($notEligible->id);
})->group('AUTH-04');

it('serves the filtered list from its own cache, never the general one', function () {
    $region = regionWithRates();
    publishedCase($region, attributes: ['zakat_category' => 'poor']);
    publishedCase($region);

    $list = app(DonorCaseList::class);

    $all = $list->page('monthly', null, 1, 12);
    $zakat = $list->page('monthly', null, 1, 12, zakatOnly: true);

    // Two lists, two keys. Without that the second request is answered with
    // the first list's cards, which is the bug this is here to prevent.
    expect($all['total'])->toBeGreaterThan($zakat['total'])
        ->and($zakat['total'])->toBe(1);
})->group('APP-07');

it('keeps the zakat door on the zakat list and a way to reach the association in the footer', function () {
    $this->seed(HomePageSeeder::class);

    // T-430 — «الزكاة المستحقة» is no longer on the bar: the association's
    // list of 13 December does not carry it. The door stays, on the tile.
    $footer = ContentCard::block('footer_link')->published()->pluck('link', 'title_ar');

    expect($footer)->toHaveKey('تواصل معنا');

    // And the page behind it exists, so the link is not a dead end.
    expect(Page::where('slug', 'contact')->where('is_published', true)->exists())->toBeTrue();

    // The zakat tile lands on the zakat list rather than on every one-time
    // need: it is the one tile a donor could act on and be wrong about.
    $tile = ContentCard::block('tile')->where('title_ar', 'زكاة مستحقة')->first();

    expect($tile?->link)->toContain('zakat=1');
})->group('APP-06');

/*
 | T-99 — the association's review of 15 October, walked on a phone.
 */

it('carries the approved logo itself in the bar and in the footer', function () {
    $html = $this->get('/')->assertSuccessful()->getContent();

    // The full lockup, not the name-only version: their instruction, and the
    // artwork is used as supplied rather than recomposed.
    expect(substr_count($html, config('brand.logo.full')))->toBeGreaterThanOrEqual(2)
        ->and($html)->not->toContain(config('brand.logo.wordmark'));
})->group('APP-06');

it('turns the hero by itself, and stops when a reader takes hold of it', function () {
    $this->seed(HomePageSeeder::class);

    expect(Banner::where('is_published', true)->count())->toBeGreaterThanOrEqual(5);

    $html = $this->get('/')->getContent();

    expect($html)->toContain('setInterval')
        // A reader pointing at a slide is reading it; it must not move.
        ->and($html)->toContain('x-on:mouseenter="stop()"')
        ->and($html)->toContain('prefers-reduced-motion');
})->group('APP-06');

it('counts the money from verified transfers only, never from pending ones', function () {
    $region = regionWithRates();
    publishedCase($region);

    // T-475 — verified on a day, as DonationService::verify writes it.
    Donation::factory()->create(['amount' => 70_000, 'status' => 'verified', 'verified_at' => now()]);
    Donation::factory()->create(['amount' => 500_000, 'status' => 'pending']);

    $html = $this->get('/')->getContent();

    // A transfer the finance desk has not matched is not money yet, and a
    // front page that counted it would be making a claim the books cannot
    // support.
    expect($html)->toContain(number_format(70_000))
        ->and($html)->not->toContain(number_format(570_000));
})->group('APP-06', 'PAY-04');

it('lets the association switch any single counter off', function () {
    $region = regionWithRates();
    publishedCase($region);

    expect($this->get('/')->getContent())->toContain(__('sanabel.public.stat_donated'));

    Setting::put('stat_donated', false);

    $html = $this->get('/')->getContent();

    // One off, the rest standing.
    expect($html)->not->toContain(__('sanabel.public.stat_donated'))
        ->and($html)->toContain(__('sanabel.public.stat_beneficiaries'));
})->group('APP-06');

it('no longer draws a partners band on the front page', function () {
    /*
     | T-99 put a partners band at the foot of this page. T-327 took it off:
     | their approved front page has no such band, and «شركاؤنا» lives in the
     | footer's own links instead.
     |
     | The rows are untouched, so nothing the association entered is lost —
     | what went is the band that drew them here.
     */
    $this->seed(HomePageSeeder::class);

    ContentCard::create([
        'block' => 'partner',
        'title_ar' => 'جمعية شريكة',
        'link' => 'https://example.test',
        'is_published' => true,
        'sort_order' => 1,
    ]);

    $html = $this->get('/')->getContent();

    expect($html)->not->toContain('جمعية شريكة')
        ->and(ContentCard::block('partner')->count())->toBe(1);
})->group('APP-06');

it('puts the six headings their page draws on the bar, each leading where it says', function () {
    $this->seed(HomePageSeeder::class);

    $nav = ContentCard::block('nav_link')->published()->pluck('link', 'title_ar');

    /*
     | T-327 — «اشتغل على نفس الشكل تماما», 26 November, gave the bar six
     | headings. T-430 — «نعتمد القائمة الرئيسية بالترتيب التالي», 13
     | December, gave it ten. T-478 — and the four that had no page have
     | one now, each «قيد التجهيز» (EachPathHasAnIntroPageOnTheMenuTest);
     | «الهدايا» and «مسار الكفاية» come back, before «تسجيل الدخول».
     */
    expect($nav->keys()->all())->toBe([
        'الحالات',
        'الفزعات',
        'الكفالات',
        'أبواب العطاء',
        'المسار الصحي',
        'المسار التطوعي',
        'براعم سنابل الوفاء',
        'سفير سنابل الوفاء',
        'أطلق فزعتك',
        'الهدايا',
        'مسار الكفاية',
        'تسجيل الدخول',
    ]);

    expect($nav['الحالات'])->toBe('/cases')
        ->and($nav['الفزعات'])->toBe('/campaigns')
        ->and($nav['الكفالات'])->toBe('/sponsorships')
        // The band of giving doors on the home page, as the drawer has it.
        ->and($nav['أبواب العطاء'])->toBe('/#zakat')
        ->and($nav['المسار الصحي'])->toContain('#health')
        ->and($nav['المسار التطوعي'])->toBe('/volunteer')
        ->and($nav['براعم سنابل الوفاء'])->toBe('/baraem')
        ->and($nav['سفير سنابل الوفاء'])->toBe('/ambassador')
        ->and($nav['أطلق فزعتك'])->toBe('/launch-campaign')
        ->and($nav['تسجيل الدخول'])->toBe('/login')
        ->and($nav['الهدايا'])->toBe('/gift')
        ->and($nav['مسار الكفاية'])->toBe('/sufficiency-path');
})->group('APP-06');

it('keeps the banner off most of a phone screen, and within the pack sizes above it', function () {
    /*
     | T-107 — «البنارات يكون أحجامهم صغيرة … مشان لما نفتح الموقع على الجوال
     | يكون كل شي واضح»، 16 October.
     |
     | A phone viewport is about 650 CSS pixels tall. The banner was 260 of
     | them before a visitor saw anything else, and the eight ways to give
     | below it were one to a row. The desktop heights are the ones the
     | association's own asset pack asks for: «البنر: ارتفاع 300–450px».
     */
    $body = $this->get(route('home'))->assertOk()->getContent();

    // T-311 moved the heights off the picture and onto the one track the
    // slides lie in, so the hero is this tall whichever slide is showing.
    expect($body)->toContain('relative aspect-[8/3] w-full')
        ->and($body)->not->toContain('h-[260px]')
        // Two tiles to a row on a phone.
        ->and($body)->toContain('grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4');
});

it('says once what the page is, and says it in Arabic', function () {
    /*
     | T-294 — two things the review found on the published page.
     |
     | The hero drew a heading per slide, so a page with five banners told a
     | reader moving by heading five different titles for one page, and the
     | campaign card called its own title the page's heading, on the home page
     | and again on the campaigns page under that page's heading.
     |
     | And every icon shipped with the drawing tool's <title>heart</title>.
     | Nothing announced it, but a browser shows it as a tooltip when a reader
     | points at the icon, so an Arabic page offered English words for its
     | decoration.
     */
    $body = $this->get('/')->assertOk()->getContent();

    expect(substr_count($body, '<h1'))->toBe(1)
        ->and($body)->toContain(__('sanabel.app_name'))
        ->and($body)->not->toContain('<title>heart</title>')
        ->and($body)->not->toContain('<title>scales</title>');
});

it('holds the slides back the one way the carousel can let them go again', function () {
    /*
     | T-295 — «الشريط بيختفي بعد ما بدّل الشريحة», 12 November.
     |
     | The slides after the first were held back with Tailwind's `hidden`, so
     | that a reader on a slow line would not see all six stacked before
     | Alpine woke up. But `x-show` only ever writes and clears the element's
     | own `display`: it cannot take a class off. So the first time the
     | carousel advanced, slide 0 was given `display:none` and slide 1 had its
     | inline style cleared onto a class that still said `display:none`. The
     | hero collapsed to two pixels and stayed collapsed until the count came
     | back round to nought, six slides later.
     |
     | The guard is still there. It is written inline, which is the one place
     | `x-show` can undo.
     */
    // The seeder puts the association's own slides on the page; the rule
    // holds for however many there are, and needs at least two to mean
    // anything at all.
    $slides = collect(
        str($this->get('/')->assertOk()->getContent())
            ->matchAll('/<div\s[^>]*?aria-roledescription="slide"/s')
    );

    expect($slides->count())->toBeGreaterThan(1);

    // Not one of them may carry a class the carousel cannot take off again.
    $slides->each(fn (string $tag) => expect($tag)->not->toMatch('/class="[^"]*\bhidden\b/'));

    // The first shows; every one after it starts hidden, inline.
    expect($slides->first())->not->toContain('display:none');

    $slides->skip(1)->each(fn (string $tag) => expect($tag)->toContain('display:none'));
});
