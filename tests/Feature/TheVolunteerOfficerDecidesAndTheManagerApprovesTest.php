<?php

/*
 | T-493 — the association, 16 December, on the volunteer path:
 |
 |   «بالنسبة للإعدادات، نعتمد العمر الأدنى 18 سنة وقائمة المهارات الواردة
 |   بالوثيقة، مع إمكانية تعديلها وتحديد المهارات الحساسة والتحقق من المؤهلات.
 |   وبالنسبة للصلاحيات، يكون قبول ورفض المتطوعين والتشغيل اليومي ومتابعة
 |   الحملات والتكليفات من اختصاص مسؤول المسار، بينما مدير المسار يكون دوره
 |   إشرافي وتطويري ومتابعة المشاريع والشراكات والاعتمادات ضمن صلاحياته.
 |   واعتماد الساعات من مسؤول البيانات».
 */

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\VolunteerHourResource;
use App\Filament\Resources\VolunteerOpportunityResource;
use App\Filament\Resources\VolunteerOpportunityResource\Pages\CreateVolunteerOpportunity;
use App\Filament\Resources\VolunteerOpportunityResource\Pages\ViewVolunteerOpportunity;
use App\Filament\Resources\VolunteerOpportunityResource\RelationManagers\ApplicationsRelationManager;
use App\Filament\Resources\VolunteerResource;
use App\Filament\Resources\VolunteerResource\Pages\ViewVolunteer;
use App\Filament\Resources\VolunteerResource\RelationManagers\SkillsRelationManager;
use App\Models\AuditLog;
use App\Models\Delegation;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Role;
use App\Models\Scopes\RegionScope;
use App\Models\Setting;
use App\Models\VolunteerOpportunity;
use App\Services\Features;
use App\Services\PermissionService;
use App\Services\VolunteerOpportunities;
use App\Services\VolunteerRegistration;
use Filament\Facades\Filament;
use Livewire\Livewire;

const T493_MIGRATION = 'database/migrations/2026_12_16_100000_the_volunteer_officer_decides_and_the_manager_approves.php';

beforeEach(function () {
    seedCore();
    $this->village = placeIn(Region::factory()->governorate()->create(), 'village');
    Features::put('volunteering', Features::ALL);

    $this->officer = userWithRole('volunteer_path_officer');
    $this->manager = userWithRole('volunteer_path_manager');
    $this->service = app(VolunteerOpportunities::class);
});

function t493Draft(Region $village, ?int $by = null): VolunteerOpportunity
{
    $opportunity = VolunteerOpportunity::create([
        'title_ar' => 'تنظيف الساحة',
        'region_id' => $village->getKey(),
        'place_ar' => 'ساحة القرية',
        'starts_at' => now()->addDays(3)->setTime(9, 0),
        'ends_at' => now()->addDays(3)->setTime(12, 0),
        'seats' => 3,
        'status' => 'draft',
    ]);

    if ($by !== null) {
        $opportunity->forceFill(['created_by' => $by])->save();
    }

    return $opportunity->fresh();
}

function t493Refusal(callable $act): string
{
    try {
        $act();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    throw new Exception('nothing was refused');
}

it('keeps 18 and the skills of the document as the defaults, both editable, and the sensitive list editable', function () {
    expect(config('sanabel.setting_defaults.volunteer_min_age'))->toBe(18)
        ->and(VolunteerRegistration::skillCatalog())->toBe(['سباكة', 'كهرباء', 'نجارة', 'دهان', 'تدريس وتقوية', 'تصوير', 'تحرير', 'تنظيف وتجهيز', 'نقل']);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    Livewire::actingAs(userWithRole('executive_director'))
        ->test(ManageSettings::class)
        ->fillForm([
            'volunteer_min_age' => 20,
            'volunteer_skills' => ['سباكة', 'كهرباء', 'إسعاف أولي'],
            'volunteer_sensitive_skills' => ['كهرباء', 'إسعاف أولي'],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    Setting::forgetLoaded();

    expect((int) Setting::value('volunteer_min_age'))->toBe(20)
        ->and(VolunteerRegistration::skillCatalog())->toBe(['سباكة', 'كهرباء', 'إسعاف أولي'])
        ->and(VolunteerRegistration::sensitiveSkills())->toBe(['كهرباء', 'إسعاف أولي']);
});

it('gives the officer the decisions and the day, and the manager the approvals and every screen of the path', function () {
    expect($this->officer->can_('decide_volunteering'))->toBeTrue()
        ->and($this->officer->can_('manage_volunteering'))->toBeTrue()
        ->and($this->officer->can_('approve_volunteering'))->toBeFalse()
        ->and($this->manager->can_('approve_volunteering'))->toBeTrue()
        ->and($this->manager->can_('decide_volunteering'))->toBeFalse()
        ->and($this->manager->can_('manage_volunteering'))->toBeFalse()
        ->and($this->manager->can_('view_volunteers'))->toBeTrue()
        // «واعتماد الساعات من مسؤول البيانات»: nobody else, the chairman included.
        ->and($this->manager->can_('review_volunteers'))->toBeFalse()
        ->and($this->officer->can_('review_volunteers'))->toBeFalse()
        ->and(userWithRole('data_supervisor')->can_('review_volunteers'))->toBeTrue()
        ->and(userWithRole('board_director')->can_('review_volunteers'))->toBeFalse()
        // The fallback approvers, and the chairman through 'all'.
        ->and(userWithRole('executive_director')->can_('approve_volunteering'))->toBeTrue()
        ->and(userWithRole('deputy_executive_director')->can_('approve_volunteering'))->toBeTrue()
        ->and(userWithRole('board_director')->can_('approve_volunteering'))->toBeTrue()
        // ت04 — «المدير المختص»: the executive director when the manager is
        // absent, so he and his deputy keep deciding the volunteers too.
        ->and(userWithRole('executive_director')->can_('decide_volunteering'))->toBeTrue()
        ->and(userWithRole('deputy_executive_director')->can_('decide_volunteering'))->toBeTrue();

    // The manager reads every screen of the path and writes nothing day to day.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    foreach ([VolunteerResource::getUrl('index'), VolunteerOpportunityResource::getUrl('index'), VolunteerHourResource::getUrl('index')] as $url) {
        $this->actingFreshly($this->manager)->get($url)->assertOk();
    }

    $this->actingFreshly($this->manager)->get(VolunteerOpportunityResource::getUrl('create'))->assertForbidden();

    $draft = t493Draft($this->village, $this->officer->getKey());

    expect($this->manager->can('update', $draft))->toBeFalse()
        ->and($this->manager->can('manage', $draft))->toBeFalse()
        ->and($this->manager->can('decide', $draft))->toBeFalse()
        ->and($this->officer->can('decide', $draft))->toBeTrue();
});

it('keeps two hands on publishing: the officer drafts, the manager publishes, and nobody publishes his own draft', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $draft = t493Draft($this->village, $this->officer->getKey());

    expect(t493Refusal(fn () => $this->service->publish($draft, $this->officer)))->toBe(__('sanabel.permissions.denied'));

    Livewire::actingAs($this->officer)
        ->test(ViewVolunteerOpportunity::class, ['record' => $draft->getKey()])
        ->assertActionHidden('publish');

    Livewire::actingAs($this->manager)
        ->test(ViewVolunteerOpportunity::class, ['record' => $draft->getKey()])
        ->assertActionHidden('close')
        ->assertActionHidden('cancel')
        ->callAction('publish');

    expect($draft->fresh()->status)->toBe('published')
        ->and($draft->fresh()->published_by)->toBe($this->manager->getKey());

    // The chairman holds both keys through 'all', and still not both hands.
    $chairman = userWithRole('board_director');
    $this->actingAs($chairman);

    Livewire::actingAs($chairman)
        ->test(CreateVolunteerOpportunity::class)
        ->fillForm([
            'title_ar' => 'فرصة الرئيس',
            'region_id' => $this->village->getKey(),
            'place_ar' => 'مدرسة القرية',
            'starts_at' => now()->addDays(4)->setTime(9, 0)->format('Y-m-d H:i'),
            'ends_at' => now()->addDays(4)->setTime(11, 0)->format('Y-m-d H:i'),
            'seats' => 2,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $own = VolunteerOpportunity::where('title_ar', 'فرصة الرئيس')->firstOrFail();

    expect($own->created_by)->toBe($chairman->getKey())
        ->and($chairman->can('publish', $own))->toBeFalse()
        ->and(t493Refusal(fn () => $this->service->publish($own, $chairman)))->toBe(__('sanabel.volunteer_opportunity.own_draft'));

    Livewire::actingAs($chairman)
        ->test(ViewVolunteerOpportunity::class, ['record' => $own->getKey()])
        ->assertActionHidden('publish');

    // The executive director, the manager's stand-in, publishes it.
    $this->service->publish($own, userWithRole('executive_director'));

    expect($own->fresh()->status)->toBe('published');
});

/*
 | ت04 — «مدير المسار التطوعي: … يقرر الاستئناف والإلغاء التشغيلي ضمن تفويضه،
 | ويعتمد الإغلاق بعد تحقق الشروط»; «مسؤول المسار التطوعي: ينشئ المسودة …
 | ويطلب الإغلاق»; ت31 — «معتمد الإغلاق … بشرط عدم كونه منشئ طلب الإغلاق».
 */
it('leaves closing and cancelling a published opportunity to an approver who did not draft it, and a draft to the officer', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    // A draft: the officer drops it; the manager has nothing to approve yet.
    $draft = t493Draft($this->village, $this->officer->getKey());

    expect($this->officer->can('cancel', $draft))->toBeTrue()
        ->and($this->manager->can('cancel', $draft))->toBeFalse()
        ->and(t493Refusal(fn () => $this->service->cancel($draft, $this->manager, 'سبب')))->toBe(__('sanabel.permissions.denied'));

    Livewire::actingAs($this->officer)
        ->test(ViewVolunteerOpportunity::class, ['record' => $draft->getKey()])
        ->assertActionHidden('close')
        ->callAction('cancel', ['reason' => 'تكررت الفرصة']);

    expect($draft->fresh()->status)->toBe('cancelled');

    // Published: the officer neither closes nor cancels it.
    $closing = t493Draft($this->village, $this->officer->getKey());
    $this->service->publish($closing, $this->manager);
    $cancelling = t493Draft($this->village, $this->officer->getKey());
    $this->service->publish($cancelling, $this->manager);

    expect(t493Refusal(fn () => $this->service->close($closing->fresh(), $this->officer)))->toBe(__('sanabel.permissions.denied'))
        ->and(t493Refusal(fn () => $this->service->cancel($cancelling->fresh(), $this->officer, 'سبب')))->toBe(__('sanabel.permissions.denied'));

    Livewire::actingAs($this->officer)
        ->test(ViewVolunteerOpportunity::class, ['record' => $closing->getKey()])
        ->assertActionHidden('close')
        ->assertActionHidden('cancel');

    // The manager closes one and cancels the other.
    Livewire::actingAs($this->manager)
        ->test(ViewVolunteerOpportunity::class, ['record' => $closing->getKey()])
        ->assertActionVisible('cancel')
        ->callAction('close');

    Livewire::actingAs($this->manager)
        ->test(ViewVolunteerOpportunity::class, ['record' => $cancelling->getKey()])
        ->callAction('cancel', ['reason' => 'الطقس']);

    expect($closing->fresh()->status)->toBe('closed')
        ->and($cancelling->fresh()->status)->toBe('cancelled');

    // The chairman holds both keys, and still does not close or cancel what he drafted.
    $chairman = userWithRole('board_director');
    $own = t493Draft($this->village, $chairman->getKey());
    $this->service->publish($own, $this->manager);
    $own = $own->fresh();

    expect($chairman->can('close', $own))->toBeFalse()
        ->and($chairman->can('cancel', $own))->toBeFalse()
        ->and(t493Refusal(fn () => $this->service->close($own, $chairman)))->toBe(__('sanabel.volunteer_opportunity.own_opportunity'))
        ->and(t493Refusal(fn () => $this->service->cancel($own, $chairman, 'سبب')))->toBe(__('sanabel.volunteer_opportunity.own_opportunity'));

    Livewire::actingAs($chairman)
        ->test(ViewVolunteerOpportunity::class, ['record' => $own->getKey()])
        ->assertActionHidden('close')
        ->assertActionHidden('cancel');

    // The executive director, standing in for the manager, closes it.
    $this->service->close($own, userWithRole('executive_director'));

    expect($own->fresh()->status)->toBe('closed');
});

it('lets the officer accept and refuse applications from the opportunity, and hides both from the manager', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $opportunity = t493Draft($this->village, $this->officer->getKey());
    $this->service->publish($opportunity, $this->manager);

    $volunteer = app(VolunteerRegistration::class)->register(null, [
        'name' => 'متطوع تجريبي',
        'email' => 't493@example.test',
        'password' => 'secret-pass-1',
        'password_confirmation' => 'secret-pass-1',
        'phone' => '0933123456',
        'region_id' => $this->village->getKey(),
        'birth_year' => now()->year - 30,
        'skills' => ['سباكة'],
        'consent' => true,
    ]);
    app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, userWithRole('data_supervisor'), 'تم');
    app(VolunteerRegistration::class)->accept($volunteer->fresh(), $this->officer);

    $application = $this->service->apply($volunteer->fresh(), $opportunity->fresh());

    Livewire::actingAs($this->manager)
        ->test(ApplicationsRelationManager::class, ['ownerRecord' => $opportunity->fresh(), 'pageClass' => ViewVolunteerOpportunity::class])
        ->assertTableActionHidden('accept', $application)
        ->assertTableActionHidden('reject', $application);

    Livewire::actingAs($this->officer)
        ->test(ApplicationsRelationManager::class, ['ownerRecord' => $opportunity->fresh(), 'pageClass' => ViewVolunteerOpportunity::class])
        ->callTableAction('accept', $application);

    expect($application->fresh()->status)->toBe('accepted')
        ->and($application->fresh()->decided_by)->toBe($this->officer->getKey());
});

it('asks the data supervisor for the qualification seen before a sensitive skill is verified', function () {
    Setting::put('volunteer_sensitive_skills', ['كهرباء']);
    $volunteer = app(VolunteerRegistration::class)->register(null, [
        'name' => 'متطوع تجريبي',
        'email' => 't493b@example.test',
        'password' => 'secret-pass-1',
        'password_confirmation' => 'secret-pass-1',
        'phone' => '0933123457',
        'region_id' => $this->village->getKey(),
        'birth_year' => now()->year - 30,
        'skills' => ['كهرباء'],
        'consent' => true,
    ]);
    $skill = $volunteer->skills()->firstOrFail();
    $supervisor = userWithRole('data_supervisor');

    expect(t493Refusal(fn () => app(VolunteerRegistration::class)->verifySkill($skill, $supervisor, now()->addYear()->toDateString())))
        ->toBe(__('sanabel.volunteer.sensitive_needs_note'));

    app(VolunteerRegistration::class)->verifySkill($skill, $supervisor, now()->addYear()->toDateString(), 'شهادة كهربائي معتمد رقم 123');

    expect($skill->fresh()->verify_note_ar)->toBe('شهادة كهربائي معتمد رقم 123')
        ->and($skill->fresh()->verified_by)->toBe($supervisor->getKey());
});

it('refuses on the form a sensitive skill verified without the qualification seen', function () {
    Setting::put('volunteer_sensitive_skills', ['كهرباء']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $volunteer = app(VolunteerRegistration::class)->register(null, [
        'name' => 'متطوع تجريبي',
        'email' => 't493c@example.test',
        'password' => 'secret-pass-1',
        'password_confirmation' => 'secret-pass-1',
        'phone' => '0933123458',
        'region_id' => $this->village->getKey(),
        'birth_year' => now()->year - 30,
        'skills' => ['كهرباء', 'سباكة'],
        'consent' => true,
    ]);
    $electric = $volunteer->skills()->where('skill', 'كهرباء')->firstOrFail();
    $plumbing = $volunteer->skills()->where('skill', 'سباكة')->firstOrFail();
    $supervisor = userWithRole('data_supervisor');

    $skills = fn () => Livewire::actingAs($supervisor)
        ->test(SkillsRelationManager::class, ['ownerRecord' => $volunteer, 'pageClass' => ViewVolunteer::class]);

    $skills()->callTableAction('verify', $electric, ['valid_until' => now()->addYear()->toDateString(), 'note' => ''])
        ->assertHasTableActionErrors(['note' => 'required']);

    expect($electric->fresh()->verified_at)->toBeNull();

    // An ordinary skill needs no note.
    $skills()->callTableAction('verify', $plumbing, ['note' => ''])
        ->assertHasNoTableActionErrors();

    $skills()->callTableAction('verify', $electric, ['valid_until' => now()->addYear()->toDateString(), 'note' => 'شهادة كهربائي معتمد رقم 123'])
        ->assertHasNoTableActionErrors();

    expect($plumbing->fresh()->verified_at)->not->toBeNull()
        ->and($electric->fresh()->verified_at)->not->toBeNull()
        ->and($electric->fresh()->verify_note_ar)->toBe('شهادة كهربائي معتمد رقم 123');
});

it('holds the new key to the deputy chairman\'s delegation and to the ceilings', function () {
    $deputy = userWithRole('deputy_board_director');
    $draft = t493Draft($this->village, $this->officer->getKey());

    // T-473 — he reads the path, and approves nothing without a delegation.
    expect($deputy->can_('view_volunteers'))->toBeTrue()
        ->and($deputy->can_('approve_volunteering'))->toBeFalse()
        ->and(in_array('approve_volunteering', PermissionService::WRITE_PERMISSIONS, true))->toBeTrue();

    Delegation::create([
        'user_id' => $deputy->getKey(),
        'granted_by' => userWithRole('board_director')->getKey(),
        'permission_keys' => ['approve_volunteering'],
        'reason_ar' => 'سفر رئيس مجلس الأمناء',
        'starts_at' => now(),
        'expires_at' => now()->addDays(3),
    ]);

    $deputy = $deputy->fresh();
    $this->service->publish($draft, $deputy);

    expect($deputy->can_('approve_volunteering'))->toBeTrue()
        ->and($draft->fresh()->published_by)->toBe($deputy->getKey());

    // T-472 / T-105 / T-432 — the ceilings refuse it whatever a row says.
    foreach (['admin', 'council', 'operations_officer', 'complaints_officer', 'integration'] as $roleKey) {
        $user = userWithRole($roleKey);
        grantPermission($user, 'approve_volunteering');

        expect($user->fresh()->can_('approve_volunteering'))->toBeFalse($roleKey);
    }
});

it('moves the grants on a live database once, one audit row each, and the new key arrives by the command', function () {
    $migration = require base_path(T493_MIGRATION);
    $decide = Permission::where('key', 'decide_volunteering')->firstOrFail();
    $manage = Permission::where('key', 'manage_volunteering')->firstOrFail();

    // As production holds it after T-487: the manager and the two directors
    // decide, the manager runs the day, the officer does not decide, and the
    // new key was never there.
    foreach (['volunteer_path_manager', 'executive_director', 'deputy_executive_director'] as $roleKey) {
        Role::where('key', $roleKey)->firstOrFail()->permissions()->syncWithoutDetaching([$decide->id => ['scope' => 'all']]);
    }
    Role::where('key', 'volunteer_path_manager')->firstOrFail()->permissions()->syncWithoutDetaching([$manage->id => ['scope' => 'all']]);
    Role::where('key', 'volunteer_path_officer')->firstOrFail()->permissions()->detach($decide->id);
    $decide->forceFill(['name_ar' => 'المسار التطوعي: قبول المتطوعين ونشر الفرص'])->save();
    Permission::where('key', 'approve_volunteering')->delete();
    AuditLog::query()->delete();

    $migration->up();
    $migration->up();

    // The two directors keep deciding as «المدير المختص» (ت04).
    expect($decide->roles()->pluck('roles.key')->sort()->values()->all())
        ->toBe(['board_director', 'deputy_executive_director', 'executive_director', 'volunteer_path_officer'])
        ->and($manage->roles()->pluck('roles.key')->sort()->values()->all())->toBe(['board_director', 'volunteer_path_officer'])
        ->and(AuditLog::where('entity_type', Role::class)->where('before_json->decide_volunteering', 'all')->count())->toBe(1)
        ->and(AuditLog::where('entity_type', Role::class)->where('before_json->manage_volunteering', 'all')->count())->toBe(1)
        ->and(AuditLog::where('entity_type', Role::class)->where('after_json->decide_volunteering', 'all')->count())->toBe(1)
        ->and(AuditLog::where('entity_type', Role::class)->count())->toBe(3)
        ->and($decide->fresh()->name_ar)->toBe(__('sanabel.permissions.keys.decide_volunteering'));

    $this->artisan('sanabel:permissions-add-missing')->assertSuccessful();

    $approve = Permission::where('key', 'approve_volunteering')->firstOrFail();

    expect($approve->roles()->pluck('roles.key')->sort()->values()->all())
        ->toBe(['board_director', 'deputy_executive_director', 'executive_director', 'volunteer_path_manager']);
});

it('keeps registration shut by default and both roles over the whole governorate', function () {
    expect(config('sanabel.features.volunteering.default'))->toBeFalse()
        ->and(RegionScope::limits($this->officer))->toBeFalse()
        ->and(RegionScope::limits($this->manager))->toBeFalse();
});
