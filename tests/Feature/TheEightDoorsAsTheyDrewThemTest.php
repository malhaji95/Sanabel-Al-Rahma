<?php

use App\Models\ContentCard;
use Database\Seeders\HomePageSeeder;

/*
 | T-353 — the eight doors as the association drew them.
 |
 | «لازم يكون نفس الترتيب وكفالة حلقة قرآنية ومصلى مفقودين», 3 December, over
 | their own front page. Neither door was missing: both were on the page under
 | the names we gave them in August, and a door's picture carries its name
 | drawn inside it, so a reader looking for «بناء مصلى» found neither the
 | words nor the picture.
 |
 | Two of these assertions are about a fresh install and the rest are about
 | the site they are running, because those are two different things here: the
 | seeder is firstOrCreate and changes no title that already exists (T-260).
 */

const THE_MIGRATION = 'database/migrations/2026_12_03_070000_the_eight_doors_as_the_association_drew_them.php';

const THE_EIGHT = [
    'كفالة يتيم',
    'كفالة أرملة',
    'زكاة مستحقة',
    'كفالة حلقة قرآنية',
    'ترميم منزل',
    'تفريج كربة',
    'بناء مصلى',
    'علاج مريض',
];

beforeEach(function () {
    seedCore();
    (new HomePageSeeder)->run();
});

function givingDoor(string $title): ContentCard
{
    return ContentCard::block('tile')->where('title_ar', $title)->firstOrFail();
}

/** The doors a donor sees, in the order they are drawn. */
function doorTitles(): array
{
    return ContentCard::published()->block('tile')
        ->orderBy('sort_order')->orderBy('id')
        ->pluck('title_ar')->all();
}

/** The state their database was in before this task. */
function theOldDoors(): void
{
    foreach ([
        ['ترميم منزل', 'ترميم منزل', 'images/doors/home-repair.webp', 1],
        ['علاج مريض', 'علاج مريض', 'images/doors/medical.webp', 2],
        ['تفريج كربة', 'تفريج كربة', 'images/doors/relief.webp', 3],
        ['كفالة يتيم', 'كفالة يتيم', 'images/doors/orphan.webp', 4],
        ['كفالة حلقة قرآنية', 'كفالة طالب علم', 'images/doors/quran-circle.webp', 5],
        ['زكاة مستحقة', 'زكاة واجبة', 'images/doors/zakat.webp', 6],
        ['بناء مصلى', 'صدقة جارية', 'images/doors/sadaqah.webp', 7],
        ['كفالة أرملة', 'رعاية أرملة', 'images/doors/widow.webp', 8],
    ] as [$now, $then, $image, $order]) {
        givingDoor($now)->update(['title_ar' => $then, 'image' => $image, 'sort_order' => $order]);
    }
}

function runTheMigration(string $direction = 'up'): void
{
    (require base_path(THE_MIGRATION))->{$direction}();
}

it('ships the eight doors in the order of their own page', function () {
    expect(doorTitles())->toBe(THE_EIGHT);
});

it('draws them on the page in that order', function () {
    // The order is a column, and a column is only as true as what the page
    // does with it.
    $html = $this->get('/')->assertOk()->getContent();

    $where = array_map(fn (string $title) => mb_strpos($html, $title), THE_EIGHT);

    expect($where)->not->toContain(false)
        ->and($where)->toBe(collect($where)->sort()->values()->all());
});

it('renames and reorders the doors a running site already has', function () {
    theOldDoors();

    expect(doorTitles())->not->toBe(THE_EIGHT);

    runTheMigration();

    expect(doorTitles())->toBe(THE_EIGHT);
});

it('brings the two new pictures with the two new names', function () {
    theOldDoors();
    runTheMigration();

    expect(givingDoor('كفالة حلقة قرآنية')->image)->toBe('images/doors/quran.webp')
        ->and(givingDoor('بناء مصلى')->image)->toBe('images/doors/mosque.webp');
});

it('leaves a picture the association uploaded exactly where it is', function () {
    theOldDoors();

    // T-260 — the panel's upload writes `home/<file>`, and anything under
    // `images/` was put there by a deploy. Only the second is a release's to
    // replace.
    givingDoor('صدقة جارية')->update(['image' => 'home/their-own-mosque.webp']);

    runTheMigration();

    expect(givingDoor('بناء مصلى')->image)->toBe('home/their-own-mosque.webp');
});

it('still finds a door the association renamed in the panel', function () {
    theOldDoors();
    givingDoor('صدقة جارية')->update(['title_ar' => 'باب المساجد']);

    runTheMigration();

    // Found by the picture it carries, which is the one thing about a door
    // that a rename in the panel does not touch.
    expect(doorTitles())->toBe(THE_EIGHT);
});

it('writes a door the site never had at all', function () {
    theOldDoors();
    givingDoor('صدقة جارية')->delete();

    runTheMigration();

    expect(doorTitles())->toBe(THE_EIGHT)
        ->and(ContentCard::block('tile')->count())->toBe(8);
});

it('puts every name and every place back', function () {
    theOldDoors();
    runTheMigration();
    runTheMigration('down');

    expect(doorTitles())->toBe([
        'ترميم منزل', 'علاج مريض', 'تفريج كربة', 'كفالة يتيم',
        'كفالة طالب علم', 'زكاة واجبة', 'صدقة جارية', 'رعاية أرملة',
    ]);
});

it('names no picture that is not on the disk', function () {
    // A door whose artwork is a path and not a file draws the empty frame of
    // T-104, which the association reads as a picture that failed to load.
    foreach (ContentCard::block('tile')->get() as $door) {
        expect(file_exists(public_path($door->image)))->toBeTrue(
            "«{$door->title_ar}» names {$door->image}, which is not there"
        );
    }
});
