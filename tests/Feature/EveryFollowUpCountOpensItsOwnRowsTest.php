<?php

use App\Filament\Pages\ApprovalFollowUp;
use App\Filament\Resources\BeneficiaryResource\Pages\ListBeneficiaries;
use App\Filament\Widgets\OverviewStats;
use App\Models\Region;
use App\Services\CaseService;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 | T-460 — the executive director, on the live site: the card «بانتظار اعتماد
 | المندوب» said 48, the follow-up page broke it down by account, and «فتح
 | القائمة» on a row opened «لا نتائج مطابقة من أصل 179».
 |
 | The count was four statuses for one account; the link was one status for
 | everybody. Each row and the card must open exactly the files they count.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
});

/** How many files the list shows when opened from this link, for the acting reader. */
function listedFrom(string $url): int
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return Livewire::withQueryParams($query)
        ->test(ListBeneficiaries::class)
        ->instance()
        ->getFilteredTableQuery()
        ->count();
}

it('opens every row of the follow-up page onto exactly the files it counts', function () {
    $village = placeIn($this->region, 'village');
    $area = placeIn($this->region, 'area');

    // A second area beside the first, so an area's row cannot be right by
    // listing the whole association.
    $otherArea = Region::create(['parent_id' => $this->region->id, 'type' => 'area', 'name_ar' => 'منطقة ثانية', 'is_active' => true]);
    $otherVillage = Region::create(['parent_id' => $otherArea->id, 'type' => 'village', 'name_ar' => 'قرية ثانية', 'is_active' => true]);

    $first = userWithRole('delegate', ['region_id' => $village->id]);
    $second = userWithRole('delegate', ['region_id' => $otherVillage->id]);

    // The four statuses, a different number of each, for two accounts; and
    // files past the delegate that no row of that table counts.
    foreach ([$first->id => [$village, 1], $second->id => [$otherVillage, 2]] as $account => [$place, $times]) {
        foreach ([...CaseService::AWAITING_FIELD, 'verified', 'pending_approval', 'published'] as $status) {
            foreach (range(1, $times) as $_) {
                familyOf($this->region, attributes: ['region_id' => $place->id])
                    ->forceFill(['created_by' => $account, 'status' => $status])
                    ->saveQuietly();
            }
        }
    }

    // And a verified file attached to the area itself rather than a village.
    familyOf($this->region, attributes: ['region_id' => $area->id])
        ->forceFill(['status' => 'verified'])
        ->saveQuietly();

    $this->actingAs(userWithRole('executive_director'));

    $page = new ApprovalFollowUp;
    $delegateRows = collect($page->awaitingDelegate());
    $areaRows = collect($page->awaitingSupervisor());

    expect($delegateRows->pluck('total', 'id')->all())
        ->toEqual([$first->id => 4, $second->id => 8])
        ->and($areaRows->pluck('total', 'id')->all())
        ->toEqual([$area->id => 2, $otherArea->id => 2]);

    foreach ([...$delegateRows, ...$areaRows] as $row) {
        expect(listedFrom($row['url']))->toBe($row['total']);
    }
});

it('opens the area card on the files it counts', function () {
    $village = placeIn($this->region, 'village');
    $delegate = userWithRole('delegate', ['region_id' => $village->id]);
    $partner = userWithRole('delegate', ['region_id' => $village->id]);

    foreach ([...CaseService::AWAITING_FIELD, 'verified', 'published'] as $status) {
        foreach ([$delegate, $partner] as $account) {
            familyOf($this->region, attributes: ['region_id' => $village->id])
                ->forceFill(['created_by' => $account->id, 'status' => $status])
                ->saveQuietly();
        }
    }

    // Outside the delegate's region: counted by neither the card nor the list.
    $elsewhere = regionWithRates();
    familyOf($elsewhere)->forceFill(['status' => 'pending_visit'])->saveQuietly();

    $this->actingAs($delegate);

    $method = new ReflectionMethod(OverviewStats::class, 'getStats');
    $method->setAccessible(true);

    $card = collect($method->invoke(new OverviewStats))
        ->first(fn ($stat) => (string) $stat->getLabel() === __('sanabel.dashboard.area_awaiting_visit'));

    expect($card)->not->toBeNull()
        ->and((int) $card->getValue())->toBe(8)
        ->and(listedFrom($card->getUrl()))->toBe(8);
});
