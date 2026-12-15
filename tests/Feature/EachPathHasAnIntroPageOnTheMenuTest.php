<?php

use App\Console\Commands\LaunchCheck;
use App\Filament\Resources\PageResource;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\AuditLog;
use App\Models\ContentCard;
use App\Models\Page;
use App\Models\Setting;
use App\Services\Features;
use Database\Seeders\HomePageSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 | T-478 — «المطلوب إظهار جميع المسارات والخدمات في القائمة الرئيسية.
 | سنزودكم بالنصوص والبنرات اللازمة، ومن طرفكم يتم تجهيز الصفحات وتنسيقها
 | وربطها بالقائمة، مع وضع عبارة «قيد التجهيز» للخدمات غير المفعلة
 | تشغيلياً», 15 December.
 |
 | The four rows T-430 left hidden with no page — each with a page of its
 | own, on the bar and in the drawer, saying «قيد التجهيز» and offering no
 | button until the association switches it off.
 */

const INTRO_MIGRATION = 'database/migrations/2026_12_15_220000_the_intro_pages_of_the_four_paths.php';

const INTRO_PATHS = [
    'المسار التطوعي' => 'volunteer',
    'براعم سنابل الوفاء' => 'baraem',
    'سفير سنابل الوفاء' => 'ambassador',
    'أطلق فزعتك' => 'launch-campaign',
];

beforeEach(function () {
    seedCore();
    (new HomePageSeeder)->run();
});

function introRow(string $title): ContentCard
{
    return ContentCard::withTrashed()->where('block', 'nav_link')->where('title_ar', $title)->sole();
}

function introSlice(string $html, string $from, string $to): string
{
    $start = strpos($html, $from);
    expect($start)->not->toBeFalse();

    $end = strpos($html, $to, $start);

    return substr($html, $start, ($end === false ? strlen($html) : $end) - $start);
}

function runIntroMigration(): void
{
    (require base_path(INTRO_MIGRATION))->up();
}

/** The bar as a reader gets it: published, in order, behind open doors. */
function introBar(): array
{
    return Features::drawable(ContentCard::where('block', 'nav_link')->where('is_published', true)
        ->orderBy('sort_order')->orderBy('id')->get())->pluck('link', 'title_ar')->all();
}

function introSnapshot(): array
{
    return [
        DB::table('content_cards')->where('block', 'nav_link')->orderBy('id')
            ->get(['id', 'title_ar', 'link', 'is_published', 'feature_flag', 'sort_order', 'deleted_at'])
            ->map(fn ($row) => (array) $row)->all(),
        DB::table('pages')->orderBy('id')
            ->get(['id', 'slug', 'title_ar', 'body_ar', 'is_published', 'is_preparing'])
            ->map(fn ($row) => (array) $row)->all(),
    ];
}

it('gives each of the four a page saying «قيد التجهيز», with no button while it does', function () {
    foreach (INTRO_PATHS as $title => $slug) {
        $page = Page::where('slug', $slug)->sole();

        // A button is set, so the switch is what keeps it off the page.
        $page->update(['cta_label_ar' => 'سجّل الآن', 'cta_link' => '/contact']);

        expect($page->is_preparing)->toBeTrue();

        $html = $this->get('/'.$slug)->assertOk()->getContent();

        expect($html)->toContain('dir="rtl"')
            ->toContain('<h1 class="text-2xl leading-snug">'.$title.'</h1>')
            ->toContain('data-testid="page-preparing"')
            ->toContain(__('sanabel.page.preparing'))
            ->not->toContain('data-testid="page-cta"')
            ->not->toContain('سجّل الآن');

        // Switched off, the notice goes and the button comes.
        $page->update(['is_preparing' => false]);

        $html = $this->get('/'.$slug)->assertOk()->getContent();

        expect($html)->not->toContain('data-testid="page-preparing"')
            ->toContain('data-testid="page-cta"')
            ->toContain('href="/contact"')
            ->toContain('سجّل الآن');
    }
});

it('draws the banner the association uploaded, and none before', function () {
    $page = Page::where('slug', 'volunteer')->sole();

    expect($this->get('/volunteer')->getContent())->not->toContain('data-testid="page-banner"');

    $page->update(['image' => 'images/banners/sharia.webp']);

    expect($this->get('/volunteer')->getContent())
        ->toContain('data-testid="page-banner"')
        ->toContain(asset('images/banners/sharia.webp'));
});

it('puts the four on the bar and in the drawer, each to its page', function () {
    foreach (INTRO_PATHS as $title => $slug) {
        expect(introRow($title)->link)->toBe('/'.$slug)
            ->and(introRow($title)->is_published)->toBeTrue();
    }

    $html = $this->get('/')->assertOk()->getContent();
    $bar = introSlice($html, 'data-testid="nav-bar"', 'data-testid="drawer-nav"');
    $drawer = introSlice($html, 'data-testid="drawer-nav"', '</div>');

    foreach ([$bar, $drawer] as $drawn) {
        foreach (INTRO_PATHS as $title => $slug) {
            expect($drawn)->toMatch('#<a\s+href="/'.preg_quote($slug, '#').'"[^>]*>\s*'.$title.'</a>#u');
        }
    }
});

it('takes «أطلق فزعتك» off the menu when the association closes فزعة', function () {
    expect(introRow('أطلق فزعتك')->feature_flag)->toBe('campaigns');

    Setting::put(Features::key('campaigns'), false);
    Setting::forgetLoaded();

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->not->toContain('href="/launch-campaign"')
        // The other three follow no door.
        ->toContain('href="/volunteer"');
});

it('lets the content manager write the page and move the switch', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs(userWithRole('content_manager'));

    expect(PageResource::canAccess())->toBeTrue();

    $page = Page::where('slug', 'baraem')->sole();

    // A link that would run a script is refused, as on the bar.
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['cta_label_ar' => 'سجّل طفلك', 'cta_link' => 'javascript:alert(1)'])
        ->call('save')
        ->assertHasFormErrors(['cta_link' => 'regex']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormSet(['is_preparing' => true])
        ->fillForm([
            'title_ar' => 'براعم سنابل الوفاء',
            'body_ar' => 'نصّ الجمعية عن البراعم.',
            'is_preparing' => false,
            'cta_label_ar' => 'سجّل طفلك',
            'cta_link' => '/register',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $page->refresh();

    expect($page->body_ar)->toBe('نصّ الجمعية عن البراعم.')
        ->and($page->is_preparing)->toBeFalse()
        ->and(AuditLog::where('entity_type', Page::class)->where('entity_id', $page->id)->where('action', 'updated')->exists())->toBeTrue();

    $html = $this->get('/baraem')->assertOk()->getContent();

    expect($html)->toContain('نصّ الجمعية عن البراعم.')
        ->not->toContain('data-testid="page-preparing"')
        ->toContain('href="/register"');
});

it('links the rows still without a link, leaves the ones the association edited, and runs twice as once', function () {
    // Back to T-430's shape: hidden and with no link.
    foreach (array_keys(INTRO_PATHS) as $title) {
        DB::table('content_cards')->where('id', introRow($title)->id)
            ->update(['link' => null, 'is_published' => false, 'feature_flag' => null]);
    }

    // Since then the association gave «سفير سنابل الوفاء» a link of its own
    // and kept it hidden, and wrote the volunteer page in its own words.
    introRow('سفير سنابل الوفاء')->update(['link' => '/s/club']);
    Page::where('slug', 'volunteer')->sole()->update(['title_ar' => 'تطوّع معنا', 'body_ar' => 'نصّهم.', 'is_preparing' => false]);

    // And one page is not there yet: its slug moved aside.
    $old = Page::where('slug', 'baraem')->sole();
    $old->update(['slug' => 'baraem-old']);

    runIntroMigration();

    expect(introRow('المسار التطوعي')->link)->toBe('/volunteer')
        ->and(introRow('المسار التطوعي')->is_published)->toBeTrue()
        ->and(introRow('أطلق فزعتك')->link)->toBe('/launch-campaign')
        ->and(introRow('أطلق فزعتك')->feature_flag)->toBe('campaigns')
        // Theirs, untouched.
        ->and(introRow('سفير سنابل الوفاء')->link)->toBe('/s/club')
        ->and(introRow('سفير سنابل الوفاء')->is_published)->toBeFalse();

    $volunteer = Page::where('slug', 'volunteer')->sole();
    expect($volunteer->title_ar)->toBe('تطوّع معنا')
        ->and($volunteer->body_ar)->toBe('نصّهم.')
        ->and($volunteer->is_preparing)->toBeFalse();

    // The missing page is written, preparing; the moved one is left.
    $baraem = Page::where('slug', 'baraem')->sole();
    expect($baraem->id)->not->toBe($old->id)
        ->and($baraem->is_preparing)->toBeTrue()
        ->and($baraem->is_published)->toBeTrue()
        ->and($old->fresh()->slug)->toBe('baraem-old');

    $first = introSnapshot();

    runIntroMigration();

    expect(introSnapshot())->toBe($first);
});

it('leaves a deleted row deleted', function () {
    $row = introRow('براعم سنابل الوفاء');
    DB::table('content_cards')->where('id', $row->id)->update(['link' => null, 'is_published' => false]);
    $row->refresh()->delete();

    runIntroMigration();

    $row = introRow('براعم سنابل الوفاء');
    expect($row->trashed())->toBeTrue()
        ->and($row->link)->toBeNull();
});

/*
 | The review of T-478.
 */
it('opens each page with its own line, and no note to ourselves the launch check would hold up', function () {
    foreach (INTRO_PATHS as $slug) {
        $page = Page::where('slug', $slug)->sole();

        expect($page->body_ar)->not->toBeEmpty()
            ->not->toContain(LaunchCheck::PLACEHOLDER);

        expect($this->get('/'.$slug)->assertOk()->getContent())
            ->not->toContain(LaunchCheck::PLACEHOLDER);
    }
});

it('puts «الهدايا» and «مسار الكفاية» on the bar, before «تسجيل الدخول», «الهدايا» behind the gift door', function () {
    $bar = introBar();

    expect(array_slice(array_keys($bar), -3))->toBe(['الهدايا', 'مسار الكفاية', 'تسجيل الدخول'])
        ->and($bar['الهدايا'])->toBe('/gift')
        ->and($bar['مسار الكفاية'])->toBe('/sufficiency-path')
        ->and(introRow('الهدايا')->feature_flag)->toBe('gift');

    $html = $this->get('/')->assertOk()->getContent();
    $drawer = introSlice($html, 'data-testid="drawer-nav"', '</div>');

    expect($drawer)->toMatch('#<a\s+href="/gift"[^>]*>\s*الهدايا</a>#u')
        ->toMatch('#<a\s+href="/sufficiency-path"[^>]*>\s*مسار الكفاية</a>#u');

    Setting::put(Features::key('gift'), false);
    Setting::forgetLoaded();

    expect(introBar())->not->toHaveKey('الهدايا')->toHaveKey('مسار الكفاية');
});

it('switches on the two rows a running site kept hidden, and leaves the ones the association changed', function () {
    // T-430 on their database: both rows kept, hidden, at T-327's places.
    DB::table('content_cards')->where('block', 'nav_link')->whereIn('title_ar', ['الهدايا', 'مسار الكفاية'])->delete();

    $gift = ContentCard::create([
        'block' => 'nav_link', 'title_ar' => 'الهدايا', 'link' => '/gift',
        'is_published' => false, 'sort_order' => 6,
    ]);
    $kifaya = ContentCard::create([
        'block' => 'nav_link', 'title_ar' => 'مسار الكفاية', 'link' => '/sufficiency-path',
        'is_published' => false, 'sort_order' => 2,
    ]);

    runIntroMigration();

    expect(array_keys(introBar()))->toBe([
        'الحالات', 'الفزعات', 'الكفالات', 'أبواب العطاء', 'المسار الصحي',
        'المسار التطوعي', 'براعم سنابل الوفاء', 'سفير سنابل الوفاء', 'أطلق فزعتك',
        'الهدايا', 'مسار الكفاية', 'تسجيل الدخول',
    ])
        ->and($gift->fresh()->is_published)->toBeTrue()
        ->and($gift->fresh()->feature_flag)->toBe('gift')
        ->and($kifaya->fresh()->is_published)->toBeTrue()
        ->and(ContentCard::where('block', 'nav_link')->where('title_ar', 'الهدايا')->count())->toBe(1);

    $first = introSnapshot();
    runIntroMigration();
    expect(introSnapshot())->toBe($first);

    // Relinked by the association, or deleted: theirs, and nothing is added.
    DB::table('content_cards')->where('id', $gift->id)->update(['link' => '/gift?occasion=eid', 'is_published' => false, 'feature_flag' => null]);
    DB::table('content_cards')->where('id', $kifaya->id)->update(['is_published' => false]);
    $kifaya->fresh()->delete();

    runIntroMigration();

    expect($gift->fresh()->is_published)->toBeFalse()
        ->and($gift->fresh()->link)->toBe('/gift?occasion=eid')
        ->and($kifaya->fresh()->trashed())->toBeTrue()
        ->and(ContentCard::withTrashed()->where('block', 'nav_link')->whereIn('title_ar', ['الهدايا', 'مسار الكفاية'])->count())->toBe(2);
});

it('goes before the sign-in row by where it leads, and after the last row of a bar the association reordered', function () {
    $hideTheTwo = function () {
        DB::table('content_cards')->where('block', 'nav_link')->whereIn('title_ar', ['الهدايا', 'مسار الكفاية'])
            ->update(['is_published' => false, 'sort_order' => 1]);
    };
    $order = fn () => array_keys(introBar());

    // Renamed, the sign-in row is still the one leading to /login.
    $hideTheTwo();
    DB::table('content_cards')->where('id', introRow('تسجيل الدخول')->id)->update(['title_ar' => 'دخول']);

    runIntroMigration();

    expect(array_slice($order(), -3))->toBe(['الهدايا', 'مسار الكفاية', 'دخول']);

    // Sign-in moved to the front: theirs, and the two follow the last row.
    $hideTheTwo();
    DB::table('content_cards')->where('title_ar', 'دخول')->update(['sort_order' => 0]);
    $before = $order();

    runIntroMigration();

    expect($order())->toBe([...$before, 'الهدايا', 'مسار الكفاية'])
        ->and($order()[0])->toBe('دخول')
        ->and(ContentCard::where('title_ar', 'دخول')->sole()->sort_order)->toBe(0);
});

it('closes /launch-campaign with the campaigns door', function () {
    $this->get('/launch-campaign')->assertOk();

    Setting::put(Features::key('campaigns'), false);
    Setting::forgetLoaded();

    $this->get('/launch-campaign')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '3600')
        ->assertSee(__('sanabel.features.closed_title'));

    // The other three follow no door.
    $this->get('/volunteer')->assertOk();
});

it('keeps «قيد التجهيز» on the four when rolled back and run again', function () {
    $other = Page::create(['slug' => 'other', 'title_ar' => 'صفحة أخرى', 'body_ar' => 'نص.', 'is_published' => true]);
    $migration = require base_path(INTRO_MIGRATION);

    $migration->down();
    $migration->up();

    foreach (INTRO_PATHS as $slug) {
        expect((bool) DB::table('pages')->where('slug', $slug)->value('is_preparing'))->toBeTrue();
    }

    // A page that is no intro page keeps the column's default.
    expect((bool) DB::table('pages')->where('id', $other->id)->value('is_preparing'))->toBeFalse();
});
