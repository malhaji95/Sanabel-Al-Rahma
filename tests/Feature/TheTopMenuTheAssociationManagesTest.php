<?php

use App\Filament\Resources\ContentCardResource;
use App\Filament\Resources\ContentCardResource\Pages\ListContentCards;
use App\Filament\Resources\NavLinkResource;
use App\Filament\Resources\NavLinkResource\Pages\CreateNavLink;
use App\Filament\Resources\NavLinkResource\Pages\EditNavLink;
use App\Filament\Resources\NavLinkResource\Pages\ListNavLinks;
use App\Models\AuditLog;
use App\Models\ContentCard;
use App\Models\Donor;
use App\Models\Setting;
use App\Services\Features;
use Database\Seeders\HomePageSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 | T-430 — «نعتمد القائمة الرئيسية بالترتيب التالي: الحالات، الفزعات،
 | الكفالات، أبواب العطاء، المسار الصحي، المسار التطوعي، براعم سنابل الوفاء،
 | سفير سنابل الوفاء، أطلق فزعتك، تسجيل الدخول. مع إبراز «أطلق فزعتك» بشكل
 | مميز. ونحتاج أن تكون القائمة الرئيسية ديناميكية وقابلة للإدارة من لوحة
 | التحكم», 13 December.
 |
 | The ten in their order, drawn from rows on the computer and on the
 | telephone; the sign-in row that becomes «حسابي»; their own screen to add,
 | hide, rename, move, delete and restore; and the migration that brings a
 | running site's bar to their list without losing what they set on it.
 */

const TOP_MENU_MIGRATION = 'database/migrations/2026_12_13_130000_the_top_menu_as_the_association_ordered_it.php';

const TOP_MENU_TEN = [
    'الحالات',
    'الفزعات',
    'الكفالات',
    'أبواب العطاء',
    'المسار الصحي',
    'المسار التطوعي',
    'براعم سنابل الوفاء',
    'سفير سنابل الوفاء',
    'أطلق فزعتك',
    'تسجيل الدخول',
];

const TOP_MENU_SHOWN = ['الحالات', 'الفزعات', 'الكفالات', 'أبواب العطاء', 'المسار الصحي', 'تسجيل الدخول'];

beforeEach(function () {
    seedCore();
    (new HomePageSeeder)->run();
});

function topMenuRow(string $title): ContentCard
{
    return ContentCard::withTrashed()->where('block', 'nav_link')->where('title_ar', $title)->firstOrFail();
}

/** The bar as a computer draws it: from its own tag to the drawer's rows. */
function topMenuBar(string $html): string
{
    $from = strpos($html, 'data-testid="nav-bar"');
    $to = strpos($html, 'data-testid="drawer-nav"');
    expect($from)->not->toBeFalse()->and($to)->not->toBeFalse();

    return substr($html, $from, $to - $from);
}

/** T-471 — the rows a telephone and a tablet open from «☰». */
function topMenuStrip(string $html): string
{
    $from = strpos($html, 'data-testid="drawer-nav"');
    expect($from)->not->toBeFalse();

    return substr($html, $from, strpos($html, '</div>', $from) - $from);
}

/** Every href in the order it appears. */
function topMenuHrefs(string $html): array
{
    preg_match_all('/href="([^"]*)"/', $html, $m);

    return $m[1];
}

function topMenuDoor(string $feature, bool $open): void
{
    Setting::put(Features::key($feature), $open);
    Setting::forgetLoaded();
}

function runTopMenuMigration(): void
{
    (require base_path(TOP_MENU_MIGRATION))->up();
}

/** What a second run must leave exactly as the first did. */
function topMenuSnapshot(): array
{
    return DB::table('content_cards')->where('block', 'nav_link')->orderBy('id')
        ->get(['id', 'title_ar', 'link', 'is_published', 'is_highlighted', 'feature_flag', 'sort_order', 'deleted_at'])
        ->map(fn ($row) => (array) $row)->all();
}

it('ships the ten in their order, all ten on, «أطلق فزعتك» the one highlighted', function () {
    $rows = ContentCard::where('block', 'nav_link')->orderBy('sort_order')->orderBy('id')->get();

    // T-478 — the four that shipped hidden have their pages now, and are on;
    // «الهدايا» and «مسار الكفاية» follow them, before «تسجيل الدخول».
    $all = [...array_slice(TOP_MENU_TEN, 0, -1), 'الهدايا', 'مسار الكفاية', 'تسجيل الدخول'];

    expect($rows->pluck('title_ar')->all())->toBe($all)
        ->and($rows->where('is_published', true)->pluck('title_ar')->values()->all())->toBe($all)
        ->and($rows->where('is_highlighted', true)->pluck('title_ar')->values()->all())->toBe(['أطلق فزعتك']);

    foreach (['المسار التطوعي' => '/volunteer', 'براعم سنابل الوفاء' => '/baraem', 'سفير سنابل الوفاء' => '/ambassador', 'أطلق فزعتك' => '/launch-campaign'] as $title => $link) {
        expect(topMenuRow($title)->link)->toBe($link);
    }
});

it('draws the bar and the telephone strip from the rows, in their order', function () {
    $html = $this->get('/')->assertOk()->getContent();
    $bar = topMenuBar($html);
    $strip = topMenuStrip($html);

    $rows = ['/cases', '/campaigns', '/sponsorships', '/#zakat', '/#health', '/volunteer', '/baraem', '/ambassador', '/launch-campaign'];
    $wanted = [...$rows, '/gift', '/sufficiency-path', route('login')];

    expect(array_values(array_intersect(topMenuHrefs($bar), $wanted)))->toBe($wanted)
        ->and(topMenuHrefs($strip))->toBe([...$rows, '/gift', '/sufficiency-path']);

    // Renamed, moved, hidden, and switched on with no link.
    topMenuRow('الحالات')->update(['title_ar' => 'الأسر']);
    topMenuRow('المسار الصحي')->update(['sort_order' => 0]);
    topMenuRow('الفزعات')->update(['is_published' => false]);
    topMenuRow('المسار التطوعي')->update(['is_published' => true, 'link' => null]);

    $html = $this->get('/')->assertOk()->getContent();

    foreach ([topMenuBar($html), topMenuStrip($html)] as $drawn) {
        expect($drawn)->toContain('>الأسر</a>')
            ->not->toContain('>الحالات</a>')
            ->not->toContain('href="/campaigns"')
            ->not->toContain('المسار التطوعي')
            ->not->toContain('href=""')
            ->and(strpos($drawn, 'href="/#health"'))->toBeLessThan(strpos($drawn, 'href="/cases"'));
    }
});

it('draws the highlighted row as the one gold button once it is switched on', function () {
    topMenuRow('أطلق فزعتك')->update(['is_published' => false]);

    $html = $this->get('/')->getContent();
    expect(topMenuBar($html))->not->toContain('btn-gold');

    topMenuRow('أطلق فزعتك')->update(['is_published' => true, 'link' => '/campaigns']);

    $html = $this->get('/')->assertOk()->getContent();

    foreach ([topMenuBar($html), topMenuStrip($html)] as $drawn) {
        expect(substr_count($drawn, 'btn-gold'))->toBe(1)
            ->and($drawn)->toMatch('/<a href="\/campaigns"\s+class="btn-gold[^"]*">أطلق فزعتك<\/a>/u');
    }
});

it('takes a row off with the door it follows, even where its link is not under that door', function () {
    topMenuRow('أبواب العطاء')->update(['feature_flag' => 'campaigns']);

    expect(topMenuBar($this->get('/')->getContent()))->toContain('href="/#zakat"');

    topMenuDoor('campaigns', false);
    $html = $this->get('/')->getContent();

    expect(topMenuBar($html))->not->toContain('href="/#zakat"')
        ->and(topMenuStrip($html))->not->toContain('href="/#zakat"')
        // A row with no flag on an anchor is not touched by the same door.
        ->and(topMenuBar($html))->toContain('href="/#health"');

    topMenuDoor('campaigns', true);

    expect(topMenuBar($this->get('/')->getContent()))->toContain('href="/#zakat"');
});

it('shows a visitor the sign-in row under its own name', function () {
    topMenuRow('تسجيل الدخول')->update(['title_ar' => 'دخول المتبرعين']);

    $bar = topMenuBar($this->get('/')->getContent());

    expect($bar)->toContain('href="'.route('login').'"')
        ->and($bar)->toContain('دخول المتبرعين')
        ->and($bar)->not->toContain(__('sanabel.public.login_or_register'))
        // In the place the association gave it: after the last heading.
        ->and(strpos($bar, 'دخول المتبرعين'))->toBeGreaterThan(strpos($bar, 'href="/#health"'));
});

it('turns the sign-in row into «حسابي» for a signed-in donor, on the bar and on the strip', function () {
    $user = userWithRole('donor', ['name' => 'أبو محمد العلي']);
    Donor::factory()->create(['user_id' => $user->id]);

    $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
    $bar = topMenuBar($html);
    $strip = topMenuStrip($html);

    expect($bar)->toContain(__('sanabel.public.my_account'))
        ->and($bar)->toContain('أبو محمد العلي')
        ->and($bar)->toContain('action="'.route('logout').'"')
        ->and($bar)->not->toContain('تسجيل الدخول')
        ->and(strpos($bar, __('sanabel.public.my_account')))->toBeGreaterThan(strpos($bar, 'href="/#health"'));

    expect($strip)->toContain('href="'.route('donor.portal').'"')
        ->and($strip)->toContain(__('sanabel.public.my_account'))
        ->and($strip)->not->toContain('/login');
});

it('sends a household from the strip to its own file', function () {
    $html = $this->actingAs(userWithRole('beneficiary'))->get('/')->assertOk()->getContent();

    expect(topMenuStrip($html))->toContain('href="'.route('family.portal').'"')
        ->not->toContain('href="'.route('donor.portal').'"');
});

it('keeps the way out for a signed-in reader when the sign-in row is hidden or deleted', function () {
    $user = userWithRole('donor');
    Donor::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    topMenuRow('تسجيل الدخول')->update(['is_published' => false]);

    $html = $this->get('/')->assertOk()->getContent();
    expect(topMenuBar($html))->toContain(__('sanabel.public.my_account'))
        ->and(substr_count($html, 'action="'.route('logout').'"'))->toBe(2);

    topMenuRow('تسجيل الدخول')->update(['is_published' => true]);
    topMenuRow('تسجيل الدخول')->delete();

    $html = $this->get('/')->assertOk()->getContent();
    expect(topMenuBar($html))->toContain(__('sanabel.public.my_account'))
        ->and(substr_count($html, 'action="'.route('logout').'"'))->toBe(2);
});

it('gives the content manager a screen to add, edit, delete and restore the headings', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $manager = userWithRole('content_manager');
    $this->actingAs($manager);

    expect(NavLinkResource::canAccess())->toBeTrue();

    $rows = ContentCard::where('block', 'nav_link')->get();

    Livewire::test(ListNavLinks::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords($rows)
        ->assertCanNotSeeTableRecords(ContentCard::where('block', '!=', 'nav_link')->get())
        ->assertTableActionExists('delete')
        ->assertTableActionExists('restore')
        ->assertTableActionDoesNotExist('forceDelete');

    // Added.
    Livewire::test(CreateNavLink::class)
        ->fillForm(['title_ar' => 'تطوّع معنا', 'link' => '/volunteer', 'is_published' => true, 'sort_order' => 11])
        ->call('create')
        ->assertHasNoFormErrors();

    $added = topMenuRow('تطوّع معنا');
    expect($added->block)->toBe('nav_link')
        ->and($added->link)->toBe('/volunteer')
        ->and($added->created_by)->toBe($manager->id);

    // A heading switched on is asked for its link.
    Livewire::test(CreateNavLink::class)
        ->fillForm(['title_ar' => 'بلا رابط', 'link' => null, 'is_published' => true])
        ->call('create')
        ->assertHasFormErrors(['link' => 'required']);

    // Renamed, relinked, moved, highlighted and tied to a door — and audited.
    $row = topMenuRow('الكفالات');

    Livewire::test(EditNavLink::class, ['record' => $row->getRouteKey()])
        ->fillForm([
            'title_ar' => 'اكفل أسرة', 'link' => '/sponsorships?x=1', 'sort_order' => 1,
            'is_highlighted' => true, 'feature_flag' => 'sponsorships',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $row->refresh();
    expect($row->title_ar)->toBe('اكفل أسرة')
        ->and($row->link)->toBe('/sponsorships?x=1')
        ->and($row->sort_order)->toBe(1)
        ->and($row->is_highlighted)->toBeTrue()
        ->and($row->feature_flag)->toBe('sponsorships')
        ->and(AuditLog::where('entity_type', ContentCard::class)->where('entity_id', $row->id)->where('action', 'updated')->exists())->toBeTrue();

    // Deleted softly: the row is still in the table, and comes back.
    Livewire::test(ListNavLinks::class)->callTableAction('delete', $row);

    expect(DB::table('content_cards')->where('id', $row->id)->value('deleted_at'))->not->toBeNull();

    Livewire::test(EditNavLink::class, ['record' => $row->getRouteKey()])
        ->assertActionExists('restore')
        ->assertActionDoesNotExist('forceDelete')
        ->callAction('restore');

    expect($row->fresh()->trashed())->toBeFalse();
});

it('keeps everyone without the content key off the screen, and the bar off the home page screen', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    $this->actingAs(userWithRole('delegate'));
    expect(NavLinkResource::canAccess())->toBeFalse();

    // The board reads and does not touch.
    $this->actingAs(userWithRole('council'));
    expect(NavLinkResource::canCreate())->toBeFalse();

    // One row, one screen: the home page screen no longer lists the bar.
    $this->actingAs(userWithRole('content_manager'));

    expect(ContentCardResource::getEloquentQuery()->where('block', 'nav_link')->count())->toBe(0)
        ->and(ContentCardResource::getEloquentQuery()->count())->toBeGreaterThan(0);

    Livewire::test(ListContentCards::class)
        ->assertSuccessful()
        ->assertCanNotSeeTableRecords(ContentCard::where('block', 'nav_link')->get());
});

it('brings a running site’s bar to their list without losing what they set on it', function () {
    /*
     | The bar as T-327 left it on their database: six published headings,
     | «كفالات» hidden on the old monthly list, a link the association typed
     | themselves, an older heading hidden, and one they deleted.
     */
    $shape = [
        'الحالات' => ['الحالات', '/cases', true, 3],
        'الفزعات' => ['فزعة', '/campaigns', true, 4],
        'الكفالات' => ['كفالات', '/cases?supportType=monthly', false, 7],
        'أبواب العطاء' => ['الزكاة المستحقة', '/cases?zakat=1', true, 5],
        'المسار الصحي' => ['المسار الصحي', '/health-path', true, 1],
        'المسار التطوعي' => ['مسار الكفاية', '/sufficiency-path', true, 2],
        'براعم سنابل الوفاء' => ['الهدايا', '/gift', true, 6],
        'سفير سنابل الوفاء' => ['الرئيسية', '/', false, 8],
        'تسجيل الدخول' => ['الأخبار', '/news', false, 9],
    ];

    $ids = [];
    foreach ($shape as $now => [$title, $link, $published, $order]) {
        $ids[$title] = topMenuRow($now)->id;
        DB::table('content_cards')->where('id', $ids[$title])->update([
            'title_ar' => $title, 'link' => $link, 'is_published' => $published,
            'sort_order' => $order, 'is_highlighted' => false,
        ]);
    }

    $deleted = topMenuRow('أطلق فزعتك');
    $deleted->delete();

    runTopMenuMigration();

    $row = fn (string $was) => ContentCard::withTrashed()->find($ids[$was]);

    // Found by its old name, and the same row.
    expect($row('فزعة')->title_ar)->toBe('الفزعات')
        ->and($row('فزعة')->link)->toBe('/campaigns')
        ->and($row('فزعة')->sort_order)->toBe(2);

    // A release's link is replaced; theirs is kept.
    expect($row('كفالات')->title_ar)->toBe('الكفالات')
        ->and($row('كفالات')->link)->toBe('/sponsorships')
        ->and($row('كفالات')->is_published)->toBeTrue()
        ->and($row('المسار الصحي')->link)->toBe('/health-path');

    // Hidden, not deleted, and never mistaken for «الحالات» by its path.
    foreach (['مسار الكفاية', 'الزكاة المستحقة', 'الهدايا', 'الرئيسية', 'الأخبار'] as $was) {
        expect($row($was)->title_ar)->toBe($was)
            ->and($row($was)->is_published)->toBeFalse()
            ->and($row($was)->trashed())->toBeFalse();
    }

    // The one they deleted stays deleted.
    expect($deleted->fresh()->trashed())->toBeTrue();

    // What was missing is written, and the bar reads as their list.
    $live = ContentCard::where('block', 'nav_link')->orderBy('sort_order')->orderBy('id');

    expect((clone $live)->whereIn('title_ar', TOP_MENU_TEN)->pluck('title_ar')->all())->toBe(TOP_MENU_TEN)
        ->and((clone $live)->where('is_published', true)->pluck('title_ar')->all())->toBe(TOP_MENU_SHOWN)
        ->and(topMenuRow('أبواب العطاء')->link)->toBe('/#zakat')
        ->and(topMenuRow('تسجيل الدخول')->link)->toBe('/login')
        ->and(ContentCard::where('title_ar', 'أطلق فزعتك')->where('block', 'nav_link')->sole()->is_highlighted)->toBeTrue();

    // Twice is once.
    $first = topMenuSnapshot();

    runTopMenuMigration();

    expect(topMenuSnapshot())->toBe($first);
});

it('leaves the bar as the association set it when the seeder runs again', function () {
    $count = ContentCard::withTrashed()->where('block', 'nav_link')->count();

    topMenuRow('الكفالات')->update(['is_published' => false]);
    topMenuRow('الحالات')->update(['title_ar' => 'الأسر']);
    topMenuRow('براعم سنابل الوفاء')->delete();
    ContentCard::create([
        'block' => 'nav_link', 'title_ar' => 'تبرّع بسهم', 'link' => '/donate',
        'is_published' => true, 'sort_order' => 4,
    ]);

    (new HomePageSeeder)->run();

    expect(topMenuRow('الكفالات')->is_published)->toBeFalse()
        ->and(topMenuRow('تبرّع بسهم')->is_published)->toBeTrue()
        ->and(topMenuRow('براعم سنابل الوفاء')->trashed())->toBeTrue()
        ->and(ContentCard::withTrashed()->where('block', 'nav_link')->where('title_ar', 'الحالات')->exists())->toBeFalse()
        ->and(ContentCard::withTrashed()->where('block', 'nav_link')->count())->toBe($count + 1);
});

/*
 | T-447 — the review of T-430.
 */

it('draws all ten on the bar from a laptop up and in the drawer below it, none breaking the page width', function () {
    foreach (['المسار التطوعي', 'براعم سنابل الوفاء', 'سفير سنابل الوفاء', 'أطلق فزعتك'] as $i => $title) {
        topMenuRow($title)->update(['is_published' => true, 'link' => '/page-'.$i]);
    }

    $html = $this->get('/')->assertOk()->getContent();
    $bar = topMenuBar($html);
    $strip = topMenuStrip($html);

    foreach (TOP_MENU_TEN as $title) {
        expect($bar)->toContain($title);
    }

    // T-471 — a visitor's way in is the foot of the drawer, not one of its rows.
    foreach (array_diff(TOP_MENU_TEN, ['تسجيل الدخول']) as $title) {
        expect($strip)->toContain($title);
    }

    // The bar itself may shrink beside the logo and wraps rather than overflows.
    expect(substr($html, strrpos(substr($html, 0, strpos($html, 'data-testid="nav-bar"')), '<nav'), 200))
        ->toContain('min-w-0')->toContain('flex-wrap');

    // Every heading on the bar is hidden below `lg` and kept on one line.
    preg_match_all('/<a\s+href="(\/[^"]*)"\s+class="([^"]*)"/u', $bar, $plain);
    $headings = array_filter(array_combine($plain[1], $plain[2]), fn ($href) => $href !== '/login', ARRAY_FILTER_USE_KEY);

    // T-478 — the nine beside sign-in, and «الهدايا» and «مسار الكفاية».
    expect($headings)->toHaveCount(11);

    foreach ($headings as $classes) {
        expect($classes)->toContain('hidden')->toContain('whitespace-nowrap')->toContain('shrink-0')
            ->and($classes)->toMatch('/\blg:(block|inline-flex)\b/')
            ->and($classes)->not->toMatch('/\bsm:(block|inline-flex)\b/');
    }

    // T-471 — below `lg` the rows are in the drawer «☰» opens, one under
    // another, and no strip scrolls sideways under the logo any more.
    $drawerTag = substr($html, strrpos(substr($html, 0, strpos($html, 'data-testid="drawer-nav"')), '<div'), 300);
    expect($drawerTag)->toContain('lg:hidden')->toContain('flex-col')
        ->and($html)->not->toContain('data-testid="nav-strip"');

    preg_match_all('/<a\s+href="[^"]*"\s+class="([^"]*)"/u', $strip, $stripLinks);
    expect($stripLinks[1])->toHaveCount(11);
});

it('gives a visitor a way to sign in on a computer when the sign-in row is hidden or deleted', function () {
    topMenuRow('تسجيل الدخول')->update(['is_published' => false]);

    $bar = topMenuBar($this->get('/')->assertOk()->getContent());

    expect($bar)->toContain('href="'.route('login').'"')
        ->and($bar)->toContain(__('sanabel.public.login_or_register'));

    topMenuRow('تسجيل الدخول')->update(['is_published' => true]);
    topMenuRow('تسجيل الدخول')->delete();

    $bar = topMenuBar($this->get('/')->assertOk()->getContent());

    expect($bar)->toContain('href="'.route('login').'"')
        ->and($bar)->toContain(__('sanabel.public.login_or_register'));

    // And only one way in while the row is there.
    topMenuRow('تسجيل الدخول')->restore();

    $bar = topMenuBar($this->get('/')->assertOk()->getContent());

    expect(substr_count($bar, 'href="'.route('login').'"'))->toBe(1)
        ->and($bar)->not->toContain(__('sanabel.public.login_or_register'));
});

it('refuses a link that is neither a path inside the site nor a web address', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs(userWithRole('content_manager'));

    foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,x', 'cases', '//evil.example/x', '//', '/\\evil.example/x', "/\t/evil.example"] as $link) {
        Livewire::test(CreateNavLink::class)
            ->fillForm(['title_ar' => 'بند', 'link' => $link, 'is_published' => true])
            ->call('create')
            ->assertHasFormErrors(['link' => 'regex']);
    }

    expect(ContentCard::where('title_ar', 'بند')->exists())->toBeFalse();

    $row = topMenuRow('الحالات');

    Livewire::test(EditNavLink::class, ['record' => $row->getRouteKey()])
        ->fillForm(['link' => 'javascript:alert(1)'])
        ->call('save')
        ->assertHasFormErrors(['link' => 'regex'])
        ->assertSee(__('sanabel.nav_link.link_invalid'));

    expect($row->fresh()->link)->toBe('/cases');

    foreach (['/volunteer', '/#health', 'https://example.org/x', 'HTTP://example.org'] as $i => $link) {
        Livewire::test(CreateNavLink::class)
            ->fillForm(['title_ar' => 'بند '.$i, 'link' => $link, 'is_published' => true])
            ->call('create')
            ->assertHasNoFormErrors();
    }
});

it('marks the highlighted row as the page the reader is on', function () {
    topMenuRow('أطلق فزعتك')->update(['is_published' => true, 'link' => '/campaigns']);
    topMenuRow('الفزعات')->update(['is_published' => false]);

    $html = $this->get('/campaigns')->assertOk()->getContent();

    foreach ([topMenuBar($html), topMenuStrip($html)] as $drawn) {
        expect($drawn)->toMatch('/<a href="\/campaigns"\s+class="btn-gold[^"]*" aria-current="page">أطلق فزعتك<\/a>/u');
    }

    expect(topMenuBar($this->get('/')->getContent()))->not->toContain('aria-current="page">أطلق فزعتك');
});

it('leaves the bar to the migration: the seeder writes no row of it', function () {
    DB::table('content_cards')->where('block', 'nav_link')->delete();

    (new HomePageSeeder)->run();

    expect(ContentCard::withTrashed()->where('block', 'nav_link')->count())->toBe(0);
});

/*
 | T-471 — «خلي القائمة على الجوال تكون ضمن القائمة الجانبية», 15 December.
 */

it('opens the menu rows on a telephone from «☰», in a drawer as tall as the screen, each door once', function () {
    $html = $this->get('/')->assertOk()->getContent();

    // The drawer is carried to the end of the page: inside the header's blur
    // it was cut to the header's own height.
    $template = strrpos(substr($html, 0, strpos($html, 'data-testid="drawer-nav"')), '<template');
    expect(substr($html, $template, 40))->toContain('x-teleport="body"');

    // «أبواب العطاء» and «المسار الصحي» are rows already, so the drawer's own
    // doors to the same places wait for a computer, where the rows are on the bar.
    preg_match_all('/<a href="([^"]*)" x-on:click="drawer = false"\s+class="([^"]*)"/u', $html, $doors);
    $doors = array_combine(array_map(fn ($href) => substr($href, strlen(url('/'))) ?: '/', $doors[1]), $doors[2]);

    expect($doors['/#zakat'])->toContain('hidden')->toContain('lg:flex')
        ->and($doors['/#health'])->toContain('hidden')->toContain('lg:flex')
        ->and($doors['/about'])->not->toContain('hidden');

    // A door no row reaches stays on every screen.
    topMenuRow('المسار الصحي')->update(['is_published' => false]);

    $html = $this->get('/')->assertOk()->getContent();
    preg_match('/<a href="'.preg_quote(url('/#health'), '/').'" x-on:click="drawer = false"\s+class="([^"]*)"/u', $html, $health);

    expect($health[1])->not->toContain('hidden')
        ->and(topMenuStrip($html))->not->toContain('href="/#health"');
});
