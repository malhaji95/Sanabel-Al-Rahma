<?php

use App\Filament\Resources\BeneficiaryResource\Pages\ListBeneficiaries;
use App\Filament\Resources\CaseReopenRequestResource;
use App\Filament\Resources\CaseReopenRequestResource\Pages\ListCaseReopenRequests;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Widgets\CoverageByRegion;
use App\Models\Beneficiary;
use App\Models\CaseReopenRequest;
use App\Models\HealthRecord;
use App\Models\Role;
use App\Models\Scopes\RegionScope;
use App\Models\User;
use App\Services\MedicalAccess;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 | T-472 — 15 December, item 8: «مسؤول المسار الصحي مسؤول عن المسار كاملاً،
 | وليس مسؤول منطقة، وبالتالي يكون نطاق اطلاعه على جميع الملفات والبيانات
 | الصحية اللازمة لعمله في كامل محافظة درعا، وكذلك مدير المسار الصحي. ويكون
 | الفرق بينهما في الاختصاصات والصلاحيات الإدارية والتشغيلية والاعتمادات، وليس
 | في النطاق الجغرافي».
 */

beforeEach(function () {
    seedCore();
    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

/** A published family in a region of its own, on the health path or not. */
function t472Family(bool $ill): Beneficiary
{
    auth()->logout();
    $family = familyOf(regionWithRates(), attributes: ['status' => 'published']);

    if ($ill) {
        HealthRecord::factory()->create(['beneficiary_id' => $family->id]);
    }

    return Beneficiary::withoutGlobalScopes()->find($family->id);
}

it('opens the health path files of every area to the officer as to the manager, and nothing more', function () {
    $here = placeIn(regionWithRates(), 'area');

    // An officer saved under T-448 with an area, one with a village, one with none.
    $officers = [
        userWithRole('health_path_officer', ['region_id' => $here->id]),
        userWithRole('health_path_officer', ['region_id' => placeIn($here, 'village')->id]),
        userWithRole('health_path_officer'),
        userWithRole('health_path_manager', ['region_id' => $here->id]),
    ];

    $farAway = t472Family(ill: true);
    $healthy = t472Family(ill: false);

    foreach ($officers as $user) {
        $role = $user->role->key;

        expect(RegionScope::limits($user))->toBeFalse($role)
            ->and(RegionScope::unplaced($user))->toBeFalse($role)
            ->and($user->can('view', $farAway))->toBeTrue($role)
            ->and(MedicalAccess::canView($user, $farAway))->toBeTrue($role)
            // Where, not what: the same keys as before.
            ->and(MedicalAccess::canEdit($user, $farAway))->toBeFalse($role)
            ->and($user->can('update', $farAway))->toBeFalse($role)
            ->and($user->can('view', $healthy))->toBeFalse($role);

        $this->actingAs($user);
        Livewire::test(ListBeneficiaries::class)
            ->assertCanSeeTableRecords([$farAway])
            ->assertCanNotSeeTableRecords([$healthy]);

        $ids = collect($this->actingAs($user, 'sanctum')->getJson('/api/cases')->assertOk()->json('data'))->pluck('id');
        expect($ids)->toContain($farAway->id)->not->toContain($healthy->id);
    }
})->group('AUTH-01');

it('lets the officer\'s account be saved with any region or none, and says the region limits nothing', function () {
    $governorate = regionWithRates();
    $officerRole = Role::where('key', 'health_path_officer')->value('id');

    expect(User::ROLE_REGION_LEVEL)->not->toHaveKey('health_path_officer');

    // The model refused a governorate for this role under T-448.
    $officer = userWithRole('health_path_officer');
    $officer->update(['region_id' => $governorate->id]);
    expect($officer->fresh()->region_id)->toBe($governorate->id);

    $this->actingAs(userWithRole('admin'));

    Livewire::test(CreateUser::class)
        ->fillForm(['role_id' => $officerRole])
        ->assertSee(__('sanabel.user.region_not_limiting'))
        ->fillForm([
            'name' => 'مسؤول المسار',
            'email' => 'health.officer@example.test',
            'password' => 'secret-password-1',
            'region_id' => $governorate->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::where('email', 'health.officer@example.test')->sole()->region_id)->toBe($governorate->id);
})->group('AUTH-01');

/*
 | T-472 — review: with the region gone, the reopen requests list fell back to
 | every request in the governorate for the health path, whose
 | `view_full_case` is 'all'. It lists the files the health path opens, and
 | the dashboard's coverage table counts those same files.
 */
it('lists the health path only the reopen requests, and counts only the coverage, of its own files', function () {
    $here = placeIn(regionWithRates(), 'area');

    $ill = t472Family(ill: true);
    $healthy = t472Family(ill: false);

    $requests = collect([$ill, $healthy])->map(fn (Beneficiary $family) => CaseReopenRequest::create([
        'beneficiary_id' => $family->id,
        'from_status' => 'closed',
        'reason_ar' => 'سبب',
        'status' => 'pending',
        'requested_by' => userWithRole('case_officer')->id,
    ]));

    foreach ([
        userWithRole('health_path_officer', ['region_id' => $here->id]),
        userWithRole('health_path_manager', ['region_id' => $here->id]),
    ] as $user) {
        $role = $user->role->key;
        $this->actingAs($user);

        Livewire::test(ListCaseReopenRequests::class)
            ->assertCanSeeTableRecords([$requests[0]])
            ->assertCanNotSeeTableRecords([$requests[1]]);

        expect(CaseReopenRequestResource::getNavigationBadge())->toBe('1', $role)
            ->and(collect((new CoverageByRegion)->getRows())->sum('families'))->toBe(1, $role);
    }

    // The case officer, whom the region does not limit either, still reads both.
    $this->actingAs(userWithRole('case_officer'));
    Livewire::test(ListCaseReopenRequests::class)->assertCanSeeTableRecords($requests);
})->group('AUTH-01');
