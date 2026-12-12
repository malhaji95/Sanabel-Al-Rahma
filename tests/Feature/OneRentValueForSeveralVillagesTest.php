<?php

use App\Models\Region;
use App\Models\RegionRentReference;

/*
 | T-404 — «مجموعة نقدر نختار لها عدة قرى», ١١ ديسمبر.
 |
 | قيمةُ إيجارٍ واحدةٌ تصلحُ لعشرِ قرىً متجاورة, وإدخالُها عشرَ مرّاتٍ عشرُ
 | فرصٍ لكتابةِ رقمٍ مختلفٍ في المرّةِ السابعة.
 |
 | والجدولُ لا يتغيّر: كلُّ صفٍّ يخصُّ قريةً واحدةً كما كان, ويُعدَّلُ وحدَه
 | بعدَ ذلك. وإنّما تُكتَبُ الصفوفُ معاً بضغطةٍ واحدة.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->area = placeIn($this->region, 'area');
});

function villageNamed(string $name, Region $area): Region
{
    return Region::create([
        'parent_id' => $area->getKey(),
        'name_ar' => $name,
        'type' => 'village',
        'is_active' => true,
    ]);
}

function rentValues(): array
{
    return [
        'family_size_band' => '4-6',
        'reference_rent' => 250000,
        'currency' => 'SYP',
        'effective_from' => '2026-01-01',
        'version' => 1,
    ];
}

it('writes one row for each village chosen, with the same value', function () {
    $villages = collect(['قرية أولى', 'قرية ثانية', 'قرية ثالثة'])
        ->map(fn (string $name) => villageNamed($name, $this->area));

    $written = RegionRentReference::writeForRegions($villages->pluck('id')->all(), rentValues());

    expect($written)->toHaveCount(3)
        ->and(RegionRentReference::whereIn('region_id', $villages->pluck('id'))->count())->toBe(3)
        ->and(RegionRentReference::whereIn('region_id', $villages->pluck('id'))->pluck('reference_rent')->unique()->all())
        ->toBe([250000]);
});

it('writes one row for one village, as it always did', function () {
    $only = villageNamed('قرية وحيدة', $this->area);

    RegionRentReference::writeForRegions([$only->getKey()], rentValues());

    expect(RegionRentReference::where('region_id', $only->getKey())->count())->toBe(1);
});

it('counts a village named twice as one', function () {
    $only = villageNamed('قرية مكرّرة', $this->area);

    RegionRentReference::writeForRegions([$only->getKey(), $only->getKey()], rentValues());

    expect(RegionRentReference::where('region_id', $only->getKey())->count())->toBe(1);
});

it('writes nothing at all when no village was chosen', function () {
    $before = RegionRentReference::count();

    expect(RegionRentReference::writeForRegions([], rentValues()))->toHaveCount(0)
        ->and(RegionRentReference::count())->toBe($before);
});

it('writes every row or none, so half a group is never left behind', function () {
    $good = villageNamed('قرية قائمة', $this->area);

    // قريةٌ لا وجودَ لها: القيدُ الأجنبيُّ يرفضُها, فيسقطُ الصفُّ الأوّلُ معها.
    expect(fn () => RegionRentReference::writeForRegions([$good->getKey(), 9_999_999], rentValues()))
        ->toThrow(Illuminate\Database\QueryException::class);

    expect(RegionRentReference::where('region_id', $good->getKey())->count())->toBe(0);
});
