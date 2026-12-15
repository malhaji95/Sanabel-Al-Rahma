<?php

use App\Exceptions\AccountSwitchRefused;
use App\Filament\Resources\BehaviourAlertResource\Pages\ListBehaviourAlerts;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\AuditLog;
use App\Models\BehaviourAlert;
use App\Models\Delegation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AccountSuspension;
use App\Services\PermissionService;
use App\Services\UnusualBehaviour;
use Database\Seeders\RoleAndPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

/*
 | T-472 — 15 December, item 6: «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس
 | الأمناء والمدير التنفيذي ونائبه فقط، وتتم إعادة تفعيل الحسابات عن طريق مدير
 | النظام، مع توثيق إجراءات الإيقاف وإعادة التفعيل في السجل الرقابي».
 */

beforeEach(function () {
    seedCore();
    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function t472EditUser(User $actor, User $target)
{
    test()->actingAs($actor);

    return Livewire::test(EditUser::class, ['record' => $target->getRouteKey()]);
}

function t472Audit(User $target): ?AuditLog
{
    return AuditLog::where('entity_type', User::class)->where('entity_id', $target->id)
        ->where('action', 'updated')->latest('id')->first();
}

it('gives the stop to the chairman, the director and his deputy, and the start again to the technical account, whatever a row says', function () {
    $matrix = collect(RoleAndPermissionSeeder::matrix(Permission::pluck('key')->all()));
    $holders = fn (string $key) => $matrix->filter(fn (array $grants) => isset($grants[$key]))->keys()->sort()->values()->all();

    expect($holders('suspend_account'))->toBe(['board_director', 'deputy_executive_director', 'executive_director'])
        ->and($holders('reactivate_account'))->toBe(['admin']);

    foreach (Role::pluck('key') as $roleKey) {
        $user = userWithRole($roleKey);

        // Every role is handed both keys by a matrix edit; only the named keep them.
        grantPermission($user, 'suspend_account');
        grantPermission($user, 'reactivate_account');
        $user->refresh();

        expect($user->can_('suspend_account'))
            ->toBe(in_array($roleKey, ['board_director', 'executive_director', 'deputy_executive_director'], true), "{$roleKey} suspend")
            ->and($user->can_('reactivate_account'))->toBe($roleKey === 'admin', "{$roleKey} reactivate");
    }

    // A break-glass grant is refused outside them too.
    expect(PermissionService::ceilingRefuses('admin', 'suspend_account'))->toBeTrue()
        ->and(PermissionService::ceilingRefuses('deputy_board_director', 'suspend_account'))->toBeTrue()
        ->and(PermissionService::ceilingRefuses('board_director', 'reactivate_account'))->toBeTrue()
        ->and(PermissionService::ceilingRefuses('executive_director', 'suspend_account'))->toBeFalse();
})->group('AUTH-01');

it('lets the chairman switch an account off from its form, on the record, and not back on', function () {
    $chairman = userWithRole('board_director');
    $target = userWithRole('case_officer');

    t472EditUser($chairman, $target)
        ->assertFormFieldIsEnabled('is_active')
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $row = t472Audit($target);

    expect($target->fresh()->is_active)->toBeFalse()
        ->and($row->actor_id)->toBe($chairman->id)
        ->and($row->before_json['is_active'] ?? null)->toBeTrue()
        ->and($row->after_json['is_active'] ?? null)->toBeFalse();

    // Stopped, it is not his to start again: the switch is locked, and a
    // request that flips it anyway saves nothing.
    t472EditUser($chairman, $target->fresh())
        ->assertFormFieldIsDisabled('is_active')
        ->fillForm(['is_active' => true])
        ->call('save');

    expect($target->fresh()->is_active)->toBeFalse();
})->group('AUTH-01');

it('lets the technical account switch a stopped account back on, on the record, and switch none off', function () {
    $admin = userWithRole('admin');
    $target = userWithRole('case_officer');

    // Active: the switch is locked for it, whatever the request says.
    t472EditUser($admin, $target)
        ->assertFormFieldIsDisabled('is_active')
        ->fillForm(['is_active' => false])
        ->call('save');

    expect($target->fresh()->is_active)->toBeTrue();

    $target->forceFill(['is_active' => false])->save();

    t472EditUser($admin, $target->fresh())
        ->assertFormFieldIsEnabled('is_active')
        ->fillForm(['is_active' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    $row = t472Audit($target);

    expect($target->fresh()->is_active)->toBeTrue()
        ->and($row->actor_id)->toBe($admin->id)
        ->and($row->before_json['is_active'] ?? null)->toBeFalse()
        ->and($row->after_json['is_active'] ?? null)->toBeTrue();
})->group('AUTH-01');

/*
 | T-472 / T-473 (T-490) — the deputy edited accounts from his own row when
 | T-472 was written; T-473 left that row the chairman's reads, so he opens no
 | account form at all without a delegation. Under a delegation of every key
 | he edits accounts as the chairman does, and still switches none off (a
 | delegation hands out no key outside his ceiling) and none back on.
 */
it('leaves the chairman\'s deputy, who edits accounts only under a delegation, neither way', function () {
    $chairman = userWithRole('board_director');
    $deputy = userWithRole('deputy_board_director');
    $active = userWithRole('case_officer');
    $stopped = userWithRole('case_officer', ['is_active' => false]);

    t472EditUser($deputy, $active)->assertForbidden();

    Delegation::create([
        'user_id' => $deputy->id, 'granted_by' => $chairman->id, 'permission_keys' => null,
        'reason_ar' => 'سفر رئيس مجلس الأمناء أسبوعين', 'starts_at' => now(), 'expires_at' => now()->addDays(14),
    ]);
    $deputy->forgetGrants();

    t472EditUser($deputy, $active)->assertFormFieldIsDisabled('is_active')->fillForm(['is_active' => false])->call('save');
    t472EditUser($deputy, $stopped)->assertFormFieldIsDisabled('is_active')->fillForm(['is_active' => true])->call('save');

    expect($active->fresh()->is_active)->toBeTrue()
        ->and($stopped->fresh()->is_active)->toBeFalse();
})->group('AUTH-01');

it('opens a new account switched on when the technical account creates it', function () {
    $this->actingAs(userWithRole('admin'));

    Livewire::test(CreateUser::class)
        ->assertFormFieldIsDisabled('is_active')
        ->fillForm([
            'name' => 'موظف جديد',
            'email' => 'new.staff@example.test',
            'password' => 'secret-password-1',
            'role_id' => Role::where('key', 'case_officer')->value('id'),
            'is_active' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::where('email', 'new.staff@example.test')->sole()->is_active)->toBeTrue();
})->group('AUTH-01');

it('takes the stop from every other role in a live database once, and writes it down', function () {
    $migration = require database_path('migrations/2026_12_15_220000_who_stops_an_account_and_who_starts_it_again.php');
    $key = Permission::where('key', 'suspend_account')->firstOrFail();

    // As production held it after T-450: the technical account and the
    // chairman's deputy among the holders.
    foreach (['admin', 'deputy_board_director'] as $roleKey) {
        Role::where('key', $roleKey)->firstOrFail()->permissions()->syncWithoutDetaching([$key->id => ['scope' => 'all']]);
    }
    $key->forceFill(['name_ar' => 'إيقاف حساب من تنبيه سلوك غير معتاد'])->save();

    $migration->up();
    $migration->up();

    $held = $key->roles()->pluck('roles.key')->sort()->values()->all();

    expect($held)->toBe(['board_director', 'deputy_executive_director', 'executive_director'])
        ->and(AuditLog::where('entity_type', Role::class)->where('before_json->suspend_account', 'all')->count())->toBe(2)
        ->and($key->fresh()->name_ar)->toBe(__('sanabel.permissions.keys.suspend_account'));
})->group('AUTH-01');

/*
 | T-472 — review. The executive director and his deputy hold the stop and no
 | manage_users, so they could stop an account only from an unusual-behaviour
 | alert. They read the accounts list now, edit nothing in it, and stop an
 | account from it with a written reason; the technical account starts one
 | again from the same list.
 */
it('lets the director and his deputy stop an account from a list they only read, with a reason, on the record', function () {
    foreach (['executive_director', 'deputy_executive_director'] as $roleKey) {
        $stopper = userWithRole($roleKey);
        $target = userWithRole('case_officer');
        $this->actingAs($stopper);

        expect(UserResource::canViewAny())->toBeTrue($roleKey)
            ->and(UserResource::canCreate())->toBeFalse($roleKey)
            ->and(UserResource::canEdit($target))->toBeFalse($roleKey);

        Livewire::test(ViewUser::class, ['record' => $target->getRouteKey()])->assertSuccessful();
        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])->assertForbidden();

        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('suspend', $target)
            ->assertTableActionHidden('edit', $target)
            ->callTableAction('suspend', $target, ['reason_ar' => ''])
            ->assertHasTableActionErrors(['reason_ar' => 'required']);

        expect($target->fresh()->is_active)->toBeTrue($roleKey);

        Livewire::test(ListUsers::class)
            ->callTableAction('suspend', $target, ['reason_ar' => 'دخول من جهاز غير معروف'])
            ->assertHasNoTableActionErrors()
            ->assertNotified(__('sanabel.unusual.suspended'));

        $named = AuditLog::where('action', 'account_switched_off')->where('entity_id', $target->id)->sole();

        expect($target->fresh()->is_active)->toBeFalse($roleKey)
            ->and($named->actor_id)->toBe($stopper->id)
            ->and($named->entity_type)->toBe(User::class)
            ->and($named->reason_ar)->toBe('دخول من جهاز غير معروف')
            ->and(t472Audit($target)->actor_id)->toBe($stopper->id)
            ->and(t472Audit($target)->after_json['is_active'] ?? null)->toBeFalse();

        // Stopped, it is not theirs to start again.
        Livewire::test(ListUsers::class)->assertTableActionHidden('reactivate', $target->fresh());
    }
})->group('AUTH-01');

it('lets the technical account start a stopped account again from the list, on the record, and stop none from it', function () {
    $admin = userWithRole('admin');
    $active = userWithRole('case_officer');
    $stopped = userWithRole('case_officer', ['is_active' => false]);
    $this->actingAs($admin);

    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('suspend', $active)
        ->assertTableActionVisible('reactivate', $stopped)
        ->callTableAction('reactivate', $stopped)
        ->assertNotified(__('sanabel.user.reactivated'));

    expect($stopped->fresh()->is_active)->toBeTrue()
        ->and(t472Audit($stopped)->actor_id)->toBe($admin->id)
        ->and(t472Audit($stopped)->before_json['is_active'] ?? null)->toBeFalse()
        ->and(t472Audit($stopped)->after_json['is_active'] ?? null)->toBeTrue();
})->group('AUTH-01');

/*
 | T-472 — review: nobody switches off their own account, and nobody switches
 | off the last working account of the technical role, the only one that
 | starts a stopped account again. Refused on the form's switch, on the list's
 | stop and on an alert's stop alike.
 */
it('refuses to switch off one\'s own account, on every path', function () {
    $chairman = userWithRole('board_director');
    $director = userWithRole('executive_director');
    $message = __('sanabel.unusual.errors.own_account');

    t472EditUser($chairman, $chairman)
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertNotified($message);

    // The list does not offer it on one's own row, and the service refuses it.
    $this->actingAs($director);
    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('suspend', $director)
        ->assertTableActionVisible('suspend', $chairman);

    expect(fn () => app(AccountSuspension::class)->suspend($director, $director, 'سبب'))
        ->toThrow(AccountSwitchRefused::class, $message);

    expect($chairman->fresh()->is_active)->toBeTrue()
        ->and($director->fresh()->is_active)->toBeTrue();
})->group('AUTH-01');

it('refuses to switch off the last working technical account, on every path, and allows it while another works', function () {
    $admin = userWithRole('admin');
    userWithRole('admin', ['is_active' => false]);
    $chairman = userWithRole('board_director');
    $director = userWithRole('executive_director');
    $message = __('sanabel.user.errors.last_reactivator');

    t472EditUser($chairman, $admin)
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertNotified($message);

    $this->actingAs($director);
    Livewire::test(ListUsers::class)
        ->callTableAction('suspend', $admin, ['reason_ar' => 'سبب'])
        ->assertNotified($message);

    $alert = BehaviourAlert::create([
        'user_id' => $admin->id, 'rule' => 'national_id_searches',
        'window_start' => now()->startOfHour(), 'window_end' => now()->endOfHour(),
        'count' => 4, 'threshold' => 3,
    ]);

    expect(fn () => app(UnusualBehaviour::class)->suspend($alert, $director, 'سبب'))
        ->toThrow(AccountSwitchRefused::class, $message);

    expect($admin->fresh()->is_active)->toBeTrue()
        ->and($alert->fresh()->suspended_at)->toBeNull();

    // With a second technical account at work, the first may be stopped.
    userWithRole('admin');

    Livewire::test(ListUsers::class)
        ->callTableAction('suspend', $admin, ['reason_ar' => 'سبب'])
        ->assertNotified(__('sanabel.unusual.suspended'));

    expect($admin->fresh()->is_active)->toBeFalse();
})->group('AUTH-01');

it('refuses to move the last working technical account to another role, his own edit included, and allows it while another works', function () {
    $admin = userWithRole('admin');
    userWithRole('admin', ['is_active' => false]);
    $chairman = userWithRole('board_director');
    $adminRole = Role::where('key', 'admin')->value('id');
    $caseOfficer = Role::where('key', 'case_officer')->value('id');
    $message = __('sanabel.user.errors.last_reactivator_role');

    t472EditUser($admin, $admin)
        ->fillForm(['role_id' => $caseOfficer])
        ->call('save')
        ->assertNotified($message);

    t472EditUser($chairman, $admin)
        ->fillForm(['role_id' => $caseOfficer])
        ->call('save')
        ->assertNotified($message);

    expect($admin->fresh()->role_id)->toBe($adminRole)
        ->and($admin->fresh()->is_active)->toBeTrue();

    // With a second technical account at work, the first moves.
    userWithRole('admin');

    t472EditUser($admin, $admin->fresh())
        ->fillForm(['role_id' => $caseOfficer])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($admin->fresh()->role_id)->toBe($caseOfficer);
})->group('AUTH-01');

/*
 | T-472 — review: a stop that fails for a fault, not a reason, is not shown
 | to the actor as if it were one. A database error carries the statement and
 | its values; only a refusal is written on the screen.
 */
it('shows a refusal on the screen and never a database error, on the list and on an alert', function () {
    $director = userWithRole('executive_director');
    $target = userWithRole('case_officer');
    $fault = new QueryException('pgsql', 'update "users" set "is_active" = ?', [false], new Exception('deadlock detected'));
    $this->actingAs($director);

    app()->instance(AccountSuspension::class, Mockery::mock(AccountSuspension::class, fn ($m) => $m->shouldReceive('suspend')->andThrow($fault)));

    expect(fn () => Livewire::test(ListUsers::class)->callTableAction('suspend', $target, ['reason_ar' => 'سبب']))
        ->toThrow(QueryException::class);

    $alert = BehaviourAlert::create([
        'user_id' => $target->id, 'rule' => 'national_id_searches',
        'window_start' => now()->startOfHour(), 'window_end' => now()->endOfHour(),
        'count' => 4, 'threshold' => 3,
    ]);

    app()->instance(UnusualBehaviour::class, Mockery::mock(UnusualBehaviour::class, fn ($m) => $m->shouldReceive('suspend')->andThrow($fault)));

    expect(fn () => Livewire::test(ListBehaviourAlerts::class)->callTableAction('suspend', $alert, ['suspend_reason_ar' => 'سبب']))
        ->toThrow(QueryException::class);

    // A refusal is still shown as written.
    $refusal = new AccountSwitchRefused(__('sanabel.unusual.errors.already_inactive'));
    app()->instance(AccountSuspension::class, Mockery::mock(AccountSuspension::class, fn ($m) => $m->shouldReceive('suspend')->andThrow($refusal)));
    app()->instance(UnusualBehaviour::class, Mockery::mock(UnusualBehaviour::class, fn ($m) => $m->shouldReceive('suspend')->andThrow($refusal)));

    Livewire::test(ListUsers::class)
        ->callTableAction('suspend', $target, ['reason_ar' => 'سبب'])
        ->assertNotified(__('sanabel.unusual.errors.already_inactive'));

    Livewire::test(ListBehaviourAlerts::class)
        ->callTableAction('suspend', $alert, ['suspend_reason_ar' => 'سبب'])
        ->assertNotified(__('sanabel.unusual.errors.already_inactive'));

    expect($target->fresh()->is_active)->toBeTrue();
})->group('AUTH-01');
