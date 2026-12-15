<?php

use App\Filament\Pages\ApprovalFollowUp;
use App\Filament\Resources\BeneficiaryResource;
use App\Filament\Resources\BeneficiaryResource\Pages\ListBeneficiaries;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Region;
use App\Models\Setting;
use App\Services\CaseService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 | T-470 — the executive director, 15 December: «نحتاج أيضاً أن يظهر توزيع عدد
 | الملفات لدى كل مندوب بحسب حالتها، سواء مسودة أو بانتظار الزيارة أو معادة
 | للتعديل أو بحاجة لإعادة تقييم، مع إمكانية الضغط على كل حالة وفتح ملفاتها
 | بشكل منفصل. ونحتاج معرفة مدة بقاء الملفات في كل حالة وإظهار الملفات
 | المتأخرة».
 |
 | As T-460: every number on the follow-up page opens exactly the files it
 | counts, for whoever reads it.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
});

/** How many files the list shows when opened from this link, for the acting reader. */
function filesBehind(string $url): int
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return Livewire::withQueryParams($query)
        ->test(ListBeneficiaries::class)
        ->instance()
        ->getFilteredTableQuery()
        ->count();
}

/** A file this account opened, in this status, for this many hours. */
function heldFor(Region $place, int $account, string $status, int $hours): Beneficiary
{
    $case = familyOf(test()->region, adults: 1, children: 0, attributes: ['region_id' => $place->id]);

    $case->forceFill(['created_by' => $account, 'status' => $status])->saveQuietly();
    $case->forceFill(['status_changed_at' => now()->subHours($hours)])->saveQuietly();

    return $case;
}

/** Every link of the two tables, against the number written beside it. */
function expectEveryLinkOpensItsCount(ApprovalFollowUp $page): void
{
    foreach ([...$page->awaitingDelegate(), ...$page->awaitingSupervisor()] as $row) {
        foreach ([$row, ...array_values($row['statuses'])] as $cell) {
            expect(filesBehind($cell['url']))->toBe($cell['total'])
                ->and(filesBehind($cell['late_url']))->toBe($cell['late'])
                ->and(filesBehind($cell['very_late_url']))->toBe($cell['very_late']);
        }
    }
}

/**
 * Two areas, a delegate in each, and one delegate whose files straddle both:
 * every waiting status at three ages, and files past the delegate's desk.
 */
function twoAreasOfFiles(): array
{
    $area = placeIn(test()->region, 'area');
    $village = placeIn(test()->region, 'village');
    $otherArea = Region::create(['parent_id' => test()->region->id, 'type' => 'area', 'name_ar' => 'منطقة ثانية', 'is_active' => true]);
    $otherVillage = Region::create(['parent_id' => $otherArea->id, 'type' => 'village', 'name_ar' => 'قرية ثانية', 'is_active' => true]);

    $first = userWithRole('delegate', ['region_id' => $village->id]);
    $second = userWithRole('delegate', ['region_id' => $otherVillage->id]);

    foreach (CaseService::AWAITING_FIELD as $i => $status) {
        // A different number in each status, and each band present.
        foreach (array_slice([1, 30, 60, 90], 0, $i + 1) as $hours) {
            heldFor($village, $first->id, $status, $hours);
            heldFor($otherVillage, $second->id, $status, $hours);
        }
    }

    // The first delegate also has files in the other area.
    heldFor($otherVillage, $first->id, 'pending_visit', 50);
    heldFor($otherVillage, $first->id, 'returned', 2);

    // Past the delegate: counted in the supervisor's table, not in these.
    heldFor($village, $first->id, 'verified', 30);
    heldFor($otherVillage, $second->id, 'verified', 70);
    heldFor($village, $first->id, 'published', 500);

    return compact('area', 'otherArea', 'first', 'second');
}

it('breaks each delegate down by status, and every count opens its files, for the executive director', function () {
    ['first' => $first, 'second' => $second, 'area' => $area, 'otherArea' => $otherArea] = twoAreasOfFiles();

    $this->actingAs(userWithRole('executive_director'));

    $page = new ApprovalFollowUp;
    $rows = collect($page->awaitingDelegate())->keyBy('id');

    expect(collect($rows[$first->id]['statuses'])->map(fn (array $cell) => $cell['total'])->all())
        ->toBe(['draft' => 1, 'pending_visit' => 3, 'returned' => 4, 'needs_reassessment' => 4])
        ->and($rows[$first->id]['total'])->toBe(12)
        // Its 30-hour file is late; the 50-hour one in the other area very late.
        ->and($rows[$first->id]['statuses']['pending_visit'])->toMatchArray(['late' => 1, 'very_late' => 1, 'oldest_hours' => 50])
        ->and($rows[$second->id]['total'])->toBe(10)
        ->and($rows[$second->id]['statuses']['needs_reassessment'])->toMatchArray(['late' => 1, 'very_late' => 2, 'oldest_hours' => 90]);

    $areas = collect($page->awaitingSupervisor())->keyBy('id');

    expect($areas[$area->id])->toMatchArray(['total' => 1, 'late' => 1, 'very_late' => 0])
        ->and($areas[$otherArea->id])->toMatchArray(['total' => 1, 'late' => 0, 'very_late' => 1]);

    expectEveryLinkOpensItsCount($page);
});

it('shows an area supervisor their own area, and every count opens its files', function () {
    ['first' => $first, 'second' => $second, 'area' => $area] = twoAreasOfFiles();

    $this->actingAs(userWithRole('area_supervisor', ['region_id' => $area->id]));

    $page = new ApprovalFollowUp;
    $rows = collect($page->awaitingDelegate())->keyBy('id');

    // The second delegate works in the other area only; the first delegate's
    // two files over there are not this supervisor's.
    expect($rows->keys()->all())->toBe([$first->id])
        ->and($rows[$first->id]['total'])->toBe(10)
        ->and($rows[$first->id]['statuses']['returned'])->toMatchArray(['total' => 3, 'late' => 1, 'very_late' => 1])
        ->and(collect($page->awaitingSupervisor())->pluck('id')->all())->toBe([$area->id]);

    expectEveryLinkOpensItsCount($page);
});

it('moves the clock when the status changes, and only then', function () {
    $delegate = userWithRole('delegate', ['region_id' => placeIn($this->region, 'village')->id]);
    $supervisor = userWithRole('area_supervisor', ['region_id' => placeIn($this->region, 'area')->id]);

    $this->travelTo(now()->startOfHour());
    $opened = now();

    $case = familyOf($this->region);
    $case->forceFill(['created_by' => $delegate->id, 'status' => 'verified'])->save();

    expect($case->refresh()->status_changed_at->equalTo($opened))->toBeTrue();

    // Writing the status it already has does not restart it.
    $this->travel(5)->days();
    $case->forceFill(['status' => 'verified'])->save();

    expect($case->refresh()->status_changed_at->equalTo($opened))->toBeTrue();

    // Sent back: the file has been «returned» since now, not since it opened.
    app(CaseService::class)->returnToField($case, $supervisor, 'ينقص إثبات الإيجار.');

    expect($case->refresh()->status)->toBe('returned')
        ->and($case->status_changed_at->equalTo(now()))->toBeTrue();

    // And a quiet write is no way round it.
    $this->travel(3)->hours();
    $case->forceFill(['status' => 'pending_visit'])->saveQuietly();

    expect($case->refresh()->status_changed_at->equalTo(now()))->toBeTrue();

    // The page reads the time in the status, not the time since opening.
    $this->travel(30)->hours();
    $this->actingAs(userWithRole('executive_director'));

    $row = collect((new ApprovalFollowUp)->awaitingDelegate())->firstWhere('id', $delegate->id);

    expect($row['statuses']['pending_visit'])->toMatchArray(['total' => 1, 'late' => 1, 'very_late' => 0, 'oldest_hours' => 30])
        ->and($row['oldest_hours'])->toBe(30);
});

it('counts the late files by the hours in the settings, and the list agrees', function () {
    $village = placeIn($this->region, 'village');
    $delegate = userWithRole('delegate', ['region_id' => $village->id]);

    foreach ([10, 30, 60] as $hours) {
        heldFor($village, $delegate->id, 'pending_visit', $hours);
    }

    // Long settled, and not waiting on anyone: never late.
    heldFor($village, $delegate->id, 'published', 900);

    $this->actingAs(userWithRole('executive_director'));

    $cell = fn () => collect((new ApprovalFollowUp)->awaitingDelegate())
        ->firstWhere('id', $delegate->id)['statuses']['pending_visit'];

    expect($cell())->toMatchArray(['total' => 3, 'late' => 1, 'very_late' => 1]);

    $overdue = fn (string $band) => filesBehind(BeneficiaryResource::getUrl('index', [
        'tableFilters' => ['overdue' => ['value' => $band]],
    ]));

    expect($overdue('late'))->toBe(1)->and($overdue('very_late'))->toBe(1);

    Setting::updateOrCreate(['key' => 'follow_up_late_hours'], ['value_json' => 8]);
    Setting::updateOrCreate(['key' => 'follow_up_very_late_hours'], ['value_json' => 12]);

    expect($cell())->toMatchArray(['late' => 1, 'very_late' => 2])
        ->and($overdue('late'))->toBe(1)
        ->and($overdue('very_late'))->toBe(2);
});

it('dates the files that already exist from the audit log, once', function () {
    $migration = require base_path('database/migrations/2026_12_15_210000_a_file_knows_when_it_entered_its_status.php');

    $this->travelTo(now()->startOfMinute());

    // Opened ten days ago, logged as sent back three days ago.
    $returned = familyOf($this->region);
    $returned->forceFill(['status' => 'returned', 'created_at' => now()->subDays(10)])->saveQuietly();

    // Logged as verified, then changed without a log: its log is not its status.
    $unlogged = familyOf($this->region);
    $unlogged->forceFill(['status' => 'pending_visit', 'created_at' => now()->subDays(8)])->saveQuietly();

    // Nothing logged about its status at all.
    $silent = familyOf($this->region);
    $silent->forceFill(['status' => 'draft', 'created_at' => now()->subDays(6)])->saveQuietly();

    // As if these files were older than the log's rows about them.
    DB::table('audit_log')->where('entity_type', Beneficiary::class)->delete();

    foreach ([
        [$returned, 'created', ['status' => 'draft'], 10],
        [$returned, 'updated', ['status' => 'returned'], 3],
        [$returned, 'updated', ['first_name' => 'تصحيح'], 1],
        [$unlogged, 'updated', ['status' => 'verified'], 4],
        [$silent, 'updated', ['first_name' => 'تصحيح'], 2],
    ] as [$case, $action, $after, $daysAgo]) {
        AuditLog::create([
            'action' => $action, 'entity_type' => Beneficiary::class, 'entity_id' => $case->id,
            'after_json' => $after, 'created_at' => now()->subDays($daysAgo),
        ]);
    }

    DB::table('beneficiaries')->update(['status_changed_at' => null]);

    $migration->up();

    $at = fn (Beneficiary $case) => $case->refresh()->status_changed_at;

    expect($at($returned)->equalTo(now()->subDays(3)))->toBeTrue()
        ->and($at($unlogged)->equalTo(now()->subDays(8)))->toBeTrue()
        ->and($at($silent)->equalTo(now()->subDays(6)))->toBeTrue()
        ->and(Beneficiary::withTrashed()->whereNull('status_changed_at')->count())->toBe(0);
});
