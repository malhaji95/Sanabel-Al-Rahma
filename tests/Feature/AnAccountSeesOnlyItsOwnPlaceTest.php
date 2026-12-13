<?php

use App\Filament\Resources\CaseReopenRequestResource;
use App\Filament\Resources\ChangeRequestResource;
use App\Filament\Resources\GraduationRequestResource;
use App\Models\Beneficiary;
use App\Models\Region;
use Illuminate\Support\Str;

/*
 | T-414 — five holes in «every list is filtered by the user's region scope»
 | (CLAUDE.md §5), found by the phase-two audit of 13 December and widened
 | while it was being fixed.
 |
 |   1. A deputy area supervisor holds area grants and an area-level region,
 |      and was not on the list of region-limited roles — so they listed,
 |      opened and edited files in every area.
 |   2. A region-limited account saved with no region at all was not limited:
 |      the global scope stepped aside, and so did three request lists.
 |   3. The public list's cache key filed that account under «all».
 |   4. The field app offered it every region, and the sync filed whatever
 |      region the telephone named.
 |   5. POST /api/cases filed a family in any region that exists, from any
 |      account allowed to create one.
 |
 | An account with no place now covers no place. And because an empty list
 | with no reason is the silence the association asked never to see again
 | (T-413), the panel says why.
 */

beforeEach(function () {
    seedCore();

    $this->regionA = regionWithRates();
    $this->regionB = regionWithRates();

    $this->areaA = placeIn($this->regionA, 'area');
    $this->villageA = placeIn($this->regionA, 'village');
    $this->villageB = placeIn($this->regionB, 'village');

    $this->fileA = familyOf($this->regionA);
    $this->fileB = familyOf($this->regionB);
});

function scopedLister($user): array
{
    test()->actingAs($user);

    return Beneficiary::query()->pluck('id')->all();
}

it('keeps a deputy area supervisor to their own area', function () {
    $deputy = userWithRole('deputy_area_supervisor', ['region_id' => $this->areaA->id]);

    expect(scopedLister($deputy))->toContain($this->fileA->id)
        ->not->toContain($this->fileB->id);
});

it('does not let a deputy open a file in another area', function () {
    $deputy = userWithRole('deputy_area_supervisor', ['region_id' => $this->areaA->id]);

    expect($deputy->can('view', $this->fileB))->toBeFalse()
        ->and($deputy->can('update', $this->fileB))->toBeFalse()
        ->and($deputy->can('view', $this->fileA))->toBeTrue();
});

it('shows a region-limited account with no region no family at all', function (string $role) {
    $unplaced = userWithRole($role);

    expect($unplaced->region_id)->toBeNull()
        ->and(scopedLister($unplaced))->toBe([]);
})->with(['delegate', 'area_supervisor', 'deputy_area_supervisor', 'association']);

it('shows such an account none of the request lists either', function () {
    $this->actingAs(userWithRole('area_supervisor'));

    foreach ([ChangeRequestResource::class, GraduationRequestResource::class, CaseReopenRequestResource::class] as $resource) {
        // The query, not the rows: an empty table could be empty for any
        // reason; a query that cannot reach a family is empty for this one.
        $sql = $resource::getEloquentQuery()->toSql();

        expect($sql)->toContain('exists');
    }
});

it('still lets an account the association has placed work as before', function () {
    $supervisor = userWithRole('area_supervisor', ['region_id' => $this->areaA->id]);

    expect(scopedLister($supervisor))->toContain($this->fileA->id)
        ->not->toContain($this->fileB->id);

    // And a role that is not region-limited sees both, region or not.
    expect(scopedLister(userWithRole('case_officer')))
        ->toContain($this->fileA->id)
        ->toContain($this->fileB->id);
});

it('tells an account with no region why its lists are empty', function () {
    $this->actingAs(userWithRole('area_supervisor'))
        ->get('/admin')
        ->assertOk()
        ->assertSee(__('sanabel.region.unassigned_title'));
});

it('says nothing of the kind to an account that has a region', function () {
    // A test of its own: switching accounts inside one request cycle trips
    // the panel's session guard, which is not what is being asked here.
    $this->actingAs(userWithRole('area_supervisor', ['region_id' => $this->areaA->id]))
        ->get('/admin')
        ->assertOk()
        ->assertDontSee(__('sanabel.region.unassigned_title'));
});

it('offers an unplaced field account no region, and says why', function () {
    $this->actingAs(userWithRole('delegate'), 'sanctum')
        ->getJson('/api/field/form')
        ->assertForbidden()
        ->assertJsonFragment(['message' => __('sanabel.region.unassigned_body')]);
});

it('refuses a sync from an unplaced field account', function () {
    $this->actingAs(userWithRole('delegate'), 'sanctum')
        ->postJson('/api/field/families/sync', ['families' => [[
            'client_uuid' => (string) Str::uuid(),
            'reached_step' => 10,
            'values' => ['beneficiaries' => ['region_id' => $this->villageB->id]],
            'rows' => [],
        ]]])
        ->assertForbidden();

    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(2);
});

it('refuses a family filed through the API in a region the account does not cover', function () {
    $delegate = userWithRole('delegate', ['region_id' => $this->villageA->id]);

    $payload = fn (Region $where, string $id) => [
        'national_id' => $id,
        'first_name' => 'عدنان',
        'father_name' => 'محمود',
        'family_name' => 'الحوراني',
        'region_id' => $where->id,
        'support_type' => 'monthly',
    ];

    $this->actingAs($delegate, 'sanctum')
        ->postJson('/api/cases', $payload($this->villageB, '11111111111'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('region_id');

    $this->actingAs($delegate, 'sanctum')
        ->postJson('/api/cases', $payload($this->villageA, '22222222222'))
        ->assertCreated();
});
