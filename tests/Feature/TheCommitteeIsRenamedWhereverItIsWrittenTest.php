<?php

use App\Models\ContentCard;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Role;

/*
 | T-340 — T-333 renamed the committee and changed nothing on the live site.
 |
 | It looked in two tables when the name lives in four, and it matched on a
 | whole string it had guessed: «لجنة الرقابة والتفتيش الداخلي», which is what
 | the seeder writes, while the live row said «الرقابة والتفتيش» because
 | somebody had shortened it by hand. The migration ran, reported success, and
 | did nothing at all.
 |
 | Both failures are written down here as tests, because a rename that reports
 | success and changes nothing is the hardest kind of defect to notice.
 */

$run = function (): void {
    (require base_path('database/migrations/2026_12_03_010000_the_committee_is_renamed_wherever_it_is_written.php'))->up();
};

beforeEach(function () {
    seedCore();
});

it('renames a title somebody had already shortened by hand', function () use ($run) {
    // Exactly what the live site carried: not the seeder's wording.
    $page = Page::create([
        'slug' => 'internal-oversight',
        'title_ar' => 'الرقابة والتفتيش',
        'body_ar' => null,
        'is_published' => true,
    ]);

    $run();

    expect($page->fresh()->title_ar)->toBe('الرقابة والتدقيق');
});

it('renames the footer link, which is a card and not a page', function () use ($run) {
    $card = ContentCard::create([
        'block' => 'footer_link',
        'title_ar' => 'لجنة الرقابة والتفتيش الداخلي',
        'link' => '/internal-oversight',
        'is_published' => true,
        'sort_order' => 4,
    ]);

    $run();

    expect($card->fresh()->title_ar)->toBe('لجنة الرقابة والتدقيق الداخلي');
});

it('renames it inside a sentence and leaves the sentence alone', function () use ($run) {
    $page = Page::create(['slug' => 'faq', 'title_ar' => 'الأسئلة الشائعة', 'is_published' => true]);

    $section = PageSection::create([
        'page_id' => $page->id,
        'kind' => 'accordion',
        'title_ar' => 'ما دور لجنة الرقابة والتفتيش؟',
        'body_ar' => 'تراجع لجنة الرقابة والتفتيش الالتزام والإجراءات.',
        'sort_order' => 1,
    ]);

    $run();

    $section->refresh();

    expect($section->title_ar)->toBe('ما دور لجنة الرقابة والتدقيق؟')
        ->and($section->body_ar)->toBe('تراجع لجنة الرقابة والتدقيق الالتزام والإجراءات.');
});

it('renames the role, whatever shape its name had taken', function () use ($run) {
    $role = Role::where('key', 'oversight_director')->sole();
    $role->update(['name_ar' => 'مدير الرقابة والتفتيش بالوكالة']);

    $run();

    expect($role->fresh()->name_ar)->toBe('مدير الرقابة والتدقيق بالوكالة');
});

it('leaves a name that does not carry the phrase exactly as it is', function () use ($run) {
    // The protection T-333 was reaching for, and missed by guessing a string.
    $page = Page::create(['slug' => 'terms', 'title_ar' => 'التفتيش الميداني', 'is_published' => true]);

    $run();

    expect($page->fresh()->title_ar)->toBe('التفتيش الميداني');
});

it('leaves no trace of the old name in the content the seeders ship', function () {
    foreach (glob(database_path('data/pages/*.json')) as $file) {
        expect(file_get_contents($file))->not->toContain('الرقابة والتفتيش', basename($file));
    }
});

it('puts the name back if the release is rolled back', function () {
    $page = Page::create(['slug' => 'internal-oversight', 'title_ar' => 'الرقابة والتدقيق', 'is_published' => true]);

    (require base_path('database/migrations/2026_12_03_010000_the_committee_is_renamed_wherever_it_is_written.php'))->down();

    expect($page->fresh()->title_ar)->toBe('الرقابة والتفتيش');
});
