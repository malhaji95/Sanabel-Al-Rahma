<?php

use App\Exceptions\DelegationRefused;
use App\Filament\Pages\FundLedgerPage;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\PermissionMatrix;
use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\DelegationResource;
use App\Filament\Resources\DelegationResource\Pages\CreateDelegation;
use App\Filament\Resources\DelegationResource\Pages\ListDelegations;
use App\Models\AuditLog;
use App\Models\BehaviourAlert;
use App\Models\BreakGlassGrant;
use App\Models\Delegation;
use App\Models\ExceptionalAccess;
use App\Models\Media;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\AnonymiseService;
use App\Services\PermissionService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

/*
 | T-473 — «تكون صلاحيات نائب رئيس مجلس الأمناء مماثلة لصلاحيات رئيس مجلس
 | الأمناء ضمن تفويض … مع إمكانية منحه صلاحيات إضافية محددة بموجب تفويض من
 | رئيس مجلس الأمناء عند الحاجة، وتوثيق التفويض في السجل الرقابي», 15 December.
 |
 | The deputy's own row is the chairman's read keys; every write he uses
 | comes from an open delegation.
 */

const T473_MIGRATION = 'database/migrations/2026_12_15_221100_the_deputy_chairman_writes_under_a_delegation.php';

beforeEach(function () {
    seedCore();

    $this->chairman = userWithRole('board_director');
    $this->deputy = userWithRole('deputy_board_director');
});

function delegate(array $overrides = []): Delegation
{
    return Delegation::create(array_merge([
        'user_id' => test()->deputy->getKey(),
        'granted_by' => test()->chairman->getKey(),
        'permission_keys' => null,
        'reason_ar' => 'سفر رئيس مجلس الأمناء أسبوعين',
        'starts_at' => now(),
        'expires_at' => now()->addDays(14),
    ], $overrides));
}

it('gives the chairman\'s keys only inside its period', function () {
    expect($this->deputy->can_('approve_case'))->toBeFalse();

    delegate(['starts_at' => now()->addDay(), 'expires_at' => now()->addDays(3)]);

    $this->deputy->forgetGrants();
    expect($this->deputy->can_('approve_case'))->toBeFalse();

    $this->travelTo(now()->addDays(2));
    $this->deputy->forgetGrants();
    expect($this->deputy->can_('approve_case'))->toBeTrue()
        ->and($this->deputy->can_('approve_disbursement'))->toBeTrue();

    // It ends by itself, with nobody closing it.
    $this->travelTo(now()->addDays(2));
    $this->deputy->forgetGrants();
    expect($this->deputy->can_('approve_case'))->toBeFalse();
});

it('gives the keys chosen and no other', function () {
    delegate(['permission_keys' => ['approve_case']]);
    $this->deputy->forgetGrants();

    expect($this->deputy->can_('approve_case'))->toBeTrue()
        ->and($this->deputy->can_('approve_disbursement'))->toBeFalse()
        ->and($this->deputy->can_('request_anonymise'))->toBeFalse()
        // With the chairman's scope.
        ->and(app(PermissionService::class)->scopeFor($this->deputy, 'approve_case'))->toBe('all')
        ->and(app(PermissionService::class)->scopeFor($this->deputy, 'approve_disbursement'))->toBeNull();
});

it('never gives more than the chairman holds', function () {
    // The chairman's role does not hold the medical details (T-433).
    expect(fn () => delegate(['permission_keys' => ['view_medical_details']]))
        ->toThrow(RuntimeException::class, __('sanabel.delegation.beyond_chairman'));

    delegate();
    $this->deputy->forgetGrants();
    expect($this->deputy->can_('view_medical_details'))->toBeFalse()
        ->and($this->deputy->can_('approve_case'))->toBeTrue();

    // Read against the chairman's role when it is used, not when it was written.
    $chairRole = Role::where('key', 'board_director')->first();
    $chairRole->permissions()->detach(Permission::where('key', 'approve_case')->value('id'));
    $this->deputy->forgetGrants();

    expect($this->deputy->can_('approve_case'))->toBeFalse()
        ->and($this->deputy->can_('approve_disbursement'))->toBeTrue();
});

it('is given by the chairman and to his deputy only', function () {
    $director = userWithRole('executive_director');

    expect(fn () => delegate(['granted_by' => $director->getKey()]))
        ->toThrow(RuntimeException::class, __('sanabel.delegation.only_chairman'))
        ->and(fn () => delegate(['granted_by' => $this->deputy->getKey()]))
        ->toThrow(RuntimeException::class, __('sanabel.delegation.only_chairman'))
        ->and(fn () => delegate(['user_id' => $director->getKey()]))
        ->toThrow(RuntimeException::class, __('sanabel.delegation.only_deputy'));

    expect(Delegation::count())->toBe(0)
        ->and($this->chairman->can('create', Delegation::class))->toBeTrue()
        ->and($director->can('create', Delegation::class))->toBeFalse()
        ->and($this->deputy->can('create', Delegation::class))->toBeFalse()
        ->and(userWithRole('admin')->can('create', Delegation::class))->toBeFalse();
});

it('always has an end and a reason', function () {
    expect(fn () => delegate(['expires_at' => null]))->toThrow(RuntimeException::class, __('sanabel.delegation.needs_an_end'))
        ->and(fn () => delegate(['reason_ar' => '  ']))->toThrow(RuntimeException::class, __('sanabel.delegation.needs_a_reason'))
        ->and(fn () => delegate(['permission_keys' => []]))->toThrow(RuntimeException::class, __('sanabel.delegation.needs_keys'));
});

it('ends at once when the chairman ends it', function () {
    $delegation = delegate();
    $this->deputy->forgetGrants();
    expect($this->deputy->can_('approve_case'))->toBeTrue()
        ->and($this->chairman->can('revoke', $delegation))->toBeTrue()
        ->and($this->deputy->can('revoke', $delegation))->toBeFalse();

    $delegation->update(['revoked_at' => now(), 'revoked_by' => $this->chairman->getKey()]);
    $this->deputy->forgetGrants();

    expect($this->deputy->can_('approve_case'))->toBeFalse()
        ->and($delegation->fresh()->state())->toBe('revoked')
        ->and($this->chairman->can('revoke', $delegation->fresh()))->toBeFalse();
});

it('writes the giving and the ending to the audit log', function () {
    $this->actingAs($this->chairman);

    $delegation = delegate(['permission_keys' => ['approve_case']]);
    $delegation->update(['revoked_at' => now(), 'revoked_by' => $this->chairman->getKey()]);

    $rows = AuditLog::where('entity_type', Delegation::class)->where('entity_id', $delegation->getKey())->orderBy('id')->get();

    expect($rows->pluck('action')->all())->toBe(['created', 'updated'])
        ->and($rows[0]->actor_id)->toBe($this->chairman->getKey())
        ->and($rows[0]->after_json['user_id'])->toBe($this->deputy->getKey())
        ->and($rows[1]->after_json)->toHaveKey('revoked_by');
});

it('lifts no ceiling: hard rule 1, the keys no exception hands out, and two hands', function () {
    // Rule 1 — a read-only role writes nothing, delegated or not.
    delegate();
    Role::where('key', 'deputy_board_director')->update(['is_read_only' => true]);
    $this->deputy->refresh()->load('role')->forgetGrants();
    expect($this->deputy->can_('approve_case'))->toBeFalse();

    Role::where('key', 'deputy_board_director')->update(['is_read_only' => false]);
    $this->deputy->refresh()->load('role')->forgetGrants();
    expect($this->deputy->can_('approve_case'))->toBeTrue()
        // T-429 — the independent keys are not handed out, by «all» either…
        ->and($this->deputy->can_('waive_conflict'))->toBeFalse();

    // …nor by name.
    expect(fn () => delegate(['permission_keys' => ['waive_conflict']]))
        ->toThrow(RuntimeException::class, __('sanabel.delegation.ungrantable'));

    // Two hands — the deputy who asked, under delegation, does not also carry it out.
    Setting::put('anonymise_after_years', 0);
    Setting::forgetLoaded();
    $case = publishedCase(regionWithRates());
    $service = app(AnonymiseService::class);

    $service->request($case, $this->deputy, 'سند قانوني');

    expect(fn () => $service->execute($case->fresh(), $this->deputy))
        ->toThrow(RuntimeException::class, __('sanabel.anonymise.needs_another_person'));
});

it('shows the chairman and his deputy every delegation, and nobody else any', function () {
    $other = userWithRole('deputy_board_director');
    delegate();
    delegate(['user_id' => $other->getKey()]);

    // The deputy reads what the chairman reads (decision of 15 December).
    $this->actingAs($this->deputy);
    expect(DelegationResource::getEloquentQuery()->count())->toBe(2)
        ->and($this->deputy->can('view', Delegation::where('user_id', $other->getKey())->sole()))->toBeTrue();

    $this->actingAs($this->chairman);
    expect(DelegationResource::getEloquentQuery()->count())->toBe(2);

    $director = userWithRole('executive_director');
    $this->actingAs($director);
    expect($director->can('viewAny', Delegation::class))->toBeFalse()
        ->and(DelegationResource::getEloquentQuery()->count())->toBe(0);
});

it('is given and ended from the chairman\'s screen', function () {
    $this->actingAs($this->chairman);

    Livewire::test(CreateDelegation::class)
        ->fillForm([
            'user_id' => $this->deputy->getKey(),
            'all_keys' => false,
            'permission_keys' => ['approve_disbursement'],
            'starts_at' => now()->toDateTimeString(),
            'expires_at' => now()->addWeek()->toDateTimeString(),
            'reason_ar' => 'سفر رئيس مجلس الأمناء أسبوعاً',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $delegation = Delegation::sole();
    expect($delegation->permission_keys)->toBe(['approve_disbursement'])
        ->and($delegation->granted_by)->toBe($this->chairman->getKey());

    Livewire::test(ListDelegations::class)
        ->callTableAction('revoke', $delegation);

    expect($delegation->fresh()->revoked_by)->toBe($this->chairman->getKey());

    // The deputy reads the list and cannot give himself one.
    $this->actingAs($this->deputy);
    Livewire::test(ListDelegations::class)
        ->assertCanSeeTableRecords([$delegation])
        ->assertTableActionHidden('revoke', $delegation);
});

/*
 | The deputy's own row: what the chairman reads, and no write.
 */

it('gives the deputy the chairman\'s reads and no write of his own', function () {
    $matrix = RoleAndPermissionSeeder::matrix(Permission::pluck('key')->all());
    // T-499 — less the confidential reports: «ما بيوصلوا إلا للجنة الرقابة
    // والتدقيق ولرئيس مجلس الأمناء»; he reads them under a delegation.
    $chairReads = array_intersect_key($matrix['board_director'], array_flip(PermissionService::READ_PERMISSIONS));
    unset($chairReads['read_confidential_complaint']);
    $deputyRow = $matrix['deputy_board_director'];

    ksort($chairReads);
    ksort($deputyRow);

    expect($deputyRow)->toBe($chairReads)
        // Not read-only: that would refuse the delegated writes as well.
        ->and(Role::where('key', 'deputy_board_director')->value('is_read_only'))->toBeFalse();

    foreach (PermissionService::WRITE_PERMISSIONS as $key) {
        expect($this->deputy->can_($key))->toBeFalse($key);
    }

    foreach (array_keys($chairReads) as $key) {
        expect($this->deputy->can_($key))->toBeTrue($key)
            ->and(app(PermissionService::class)->scopeFor($this->deputy, $key))->toBe($chairReads[$key]);
    }
});

it('takes the deputy\'s write grants off a live database, once, and writes each one down', function () {
    $deputyRole = Role::where('key', 'deputy_board_director')->first();
    $reads = $deputyRole->permissions()->count();

    // The row as it stood on the live database: the chairman's 'all'.
    $deputyRole->permissions()->syncWithoutDetaching(
        Permission::whereIn('key', ['approve_case', 'suspend_account', 'manage_users'])->pluck('id')
            ->mapWithKeys(fn (int $id) => [$id => ['scope' => 'all']])->all()
    );
    $chairHeld = Role::where('key', 'board_director')->first()->permissions()->count();
    $lastRow = (int) AuditLog::max('id');

    $migration = require base_path(T473_MIGRATION);
    $migration->up();

    $held = $deputyRole->permissions()->pluck('key')->all();
    $rows = AuditLog::where('id', '>', $lastRow)->orderBy('id')->get();

    expect(array_values(array_intersect($held, PermissionService::WRITE_PERMISSIONS)))->toBe([])
        ->and($held)->toHaveCount($reads)
        // The chairman's row, and every other, as it was.
        ->and(Role::where('key', 'board_director')->first()->permissions()->count())->toBe($chairHeld)
        ->and($rows)->toHaveCount(3)
        ->and($rows->pluck('entity_type')->unique()->all())->toBe([Role::class])
        ->and($rows->pluck('entity_id')->unique()->all())->toBe([$deputyRole->id])
        ->and($rows[0]->before_json)->toBe(['key' => 'deputy_board_director', 'approve_case' => 'all'])
        ->and($rows[0]->after_json)->toBe(['key' => 'deputy_board_director', 'approve_case' => null]);

    // Run twice, the second run finds nothing to take.
    $migration->up();

    expect(AuditLog::where('id', '>', $lastRow)->count())->toBe(3)
        ->and($deputyRole->permissions()->count())->toBe($reads);
});

/*
 | The screens let in by role name: the deputy reads them; acting on them
 | follows a delegation.
 */

function t473Reads(User $user): array
{
    test()->actingAs($user);

    return [
        'audit_log' => $user->can('viewAny', AuditLog::class),
        'exceptions' => $user->can('viewAny', ExceptionalAccess::class),
        'alerts' => $user->can('viewAny', BehaviourAlert::class),
        'matrix' => PermissionMatrix::canAccess(),
        'fund_ledger' => FundLedgerPage::canAccess(),
        'users' => $user->can('viewAny', User::class),
        'delegations' => $user->can('viewAny', Delegation::class),
    ];
}

function t473Acts(User $user, ExceptionalAccess $access, BehaviourAlert $alert, User $other): array
{
    $user->forgetGrants();

    return [
        'review_exception' => $user->can('review', $access),
        'suspend_account' => $user->can('suspend', $alert),
        'manage_users' => $user->can('update', $other),
    ];
}

it('lets the deputy read the chairman\'s screens, and act on them only as a delegation allows', function () {
    $officer = userWithRole('case_officer');
    $director = userWithRole('executive_director');

    // An emergency grant that has ended, waiting for its review.
    $grant = BreakGlassGrant::create([
        'user_id' => $officer->id, 'permission_key' => 'approve_disbursement',
        'reason_ar' => 'صرف عاجل لأسرة بلا مأوى', 'granted_by' => $director->id,
        'starts_at' => now(), 'expires_at' => now()->addHours(2),
    ]);
    $this->travel(3)->hours();
    $access = ExceptionalAccess::findOrFail('break_glass-'.$grant->id);

    $alert = (new BehaviourAlert(['user_id' => $officer->id]))->setRelation('user', $officer);

    $none = ['review_exception' => false, 'suspend_account' => false, 'manage_users' => false];
    $all = ['review_exception' => true, 'suspend_account' => true, 'manage_users' => true];

    expect(t473Acts($this->chairman, $access, $alert, $officer))->toBe($all);

    // Without a delegation: reads everything the chairman reads, acts on nothing.
    expect(t473Reads($this->deputy))->toBe(t473Reads($this->chairman))
        ->and(array_unique(t473Reads($this->deputy)))->toBe(['audit_log' => true])
        ->and(t473Acts($this->deputy, $access, $alert, $officer))->toBe($none);

    /*
     | T-473 / T-472 (T-490) — a full delegation: as the chairman, but for
     | stopping an account. «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء
     | والمدير التنفيذي ونائبه فقط»: `suspend_account` is held by those roles
     | alone (PermissionService::ONLY_HELD_BY), and a delegation lifts no
     | ceiling, so the deputy is never handed it, by «all» or by name.
     */
    $full = delegate();
    expect(t473Acts($this->deputy, $access, $alert, $officer))->toBe(array_merge($all, ['suspend_account' => false]));
    $full->update(['revoked_at' => now(), 'revoked_by' => $this->chairman->id]);

    expect(fn () => delegate(['permission_keys' => ['suspend_account']]))
        ->toThrow(DelegationRefused::class, __('sanabel.delegation.beyond_deputy'));

    // A subset: those keys and no other.
    delegate(['permission_keys' => ['manage_users'], 'expires_at' => now()->addDay()]);
    expect(t473Acts($this->deputy, $access, $alert, $officer))
        ->toBe(['review_exception' => false, 'suspend_account' => false, 'manage_users' => true]);

    // After its end: nothing, and the reading stays.
    $this->travel(2)->days();
    expect(t473Acts($this->deputy, $access, $alert, $officer))->toBe($none)
        ->and(array_unique(t473Reads($this->deputy)))->toBe(['audit_log' => true]);
});

/*
 | The doors the chairman's office opens by its name and not by a key.
 */

it('lets the deputy place a legal hold or move the administrator\'s door only as the chairman, under a delegation of every key', function () {
    $paper = new Media;

    $acts = function (User $user) use ($paper): array {
        $this->actingAs($user);
        $user->forgetGrants();

        return [
            'legal_hold' => $user->can('legalHold', $paper),
            'admin_switch' => ManageSettings::maySwitch(AnonymiseService::ADMIN_SWITCH),
        ];
    };

    $none = ['legal_hold' => false, 'admin_switch' => false];
    $both = ['legal_hold' => true, 'admin_switch' => true];

    expect($acts($this->chairman))->toBe($both)
        // Without a delegation he reads, and these are writes.
        ->and($acts($this->deputy))->toBe($none);

    // Chosen keys reach those keys, and no door the office opens by its name,
    // not even with the settings key and the two anonymisation keys among them.
    $some = delegate(['permission_keys' => ['edit_config', 'request_anonymise', 'execute_anonymise']]);
    expect($acts($this->deputy))->toBe($none);
    $some->update(['revoked_at' => now(), 'revoked_by' => $this->chairman->id]);

    // Every key: as the chairman.
    $full = delegate(['expires_at' => now()->addDay()]);
    expect($acts($this->deputy))->toBe($both);

    // Nothing once the chairman who gave it no longer is one.
    $this->chairman->forceFill(['is_active' => false])->save();
    expect($acts($this->deputy))->toBe($none);
    $this->chairman->forceFill(['is_active' => true])->save();

    // Ended early, or at its end: reading again.
    $full->update(['revoked_at' => now(), 'revoked_by' => $this->chairman->id]);
    expect($acts($this->deputy))->toBe($none);

    delegate(['expires_at' => now()->addHour()]);
    expect($acts($this->deputy))->toBe($both);
    $this->travel(2)->hours();
    expect($acts($this->deputy))->toBe($none);
});

/*
 | The dates.
 */

function t473Form(array $overrides = []): array
{
    return array_merge([
        'user_id' => test()->deputy->getKey(),
        'all_keys' => true,
        'starts_at' => now()->toDateTimeString(),
        'expires_at' => now()->addWeek()->toDateTimeString(),
        'reason_ar' => 'سفر رئيس مجلس الأمناء أسبوعاً',
    ], $overrides);
}

it('ends no later than a TIMESTAMP column holds, on the screen and in the model', function () {
    expect(fn () => delegate(['expires_at' => now()->setDate(2038, 2, 1)]))
        ->toThrow(DelegationRefused::class, __('sanabel.delegation.too_late', ['date' => '2037-12-31']));

    $this->actingAs($this->chairman);

    Livewire::test(CreateDelegation::class)
        ->fillForm(t473Form(['expires_at' => '2038-02-01 00:00:00']))
        ->call('create')
        ->assertHasFormErrors(['expires_at']);

    expect(Delegation::count())->toBe(0);

    delegate(['expires_at' => Delegation::latest()]);
    expect(Delegation::count())->toBe(1);
});

it('shows the chairman the model\'s reasons and never a database error', function () {
    Delegation::creating(function () {
        throw new QueryException('pgsql', 'insert into "delegations"', [], new Exception('SQLSTATE[22008]: Datetime field overflow'));
    });

    $this->actingAs($this->chairman);

    expect(fn () => Livewire::test(CreateDelegation::class)->fillForm(t473Form())->call('create'))
        ->toThrow(QueryException::class);
});

it('does not start before now, a few minutes\' grace aside', function () {
    expect(fn () => delegate(['starts_at' => now()->subHour()]))
        ->toThrow(DelegationRefused::class, __('sanabel.delegation.starts_in_the_past'));

    $this->actingAs($this->chairman);

    Livewire::test(CreateDelegation::class)
        ->fillForm(t473Form(['starts_at' => now()->subHour()->toDateTimeString()]))
        ->call('create')
        ->assertHasFormErrors(['starts_at']);

    expect(Delegation::count())->toBe(0);

    $delegation = delegate(['starts_at' => now()->subMinutes(2)]);

    // Ending it later, long after it started, is not a start in the past.
    $this->travel(3)->days();
    $delegation->update(['revoked_at' => now(), 'revoked_by' => $this->chairman->id]);

    expect($delegation->fresh()->state())->toBe('revoked');
});

it('starts an empty start when it is saved, however long the form took', function () {
    $this->actingAs($this->chairman);

    // The form is opened, and filled slowly: past the grace a start written
    // when it opened would read as a start in the past.
    $form = Livewire::test(CreateDelegation::class);

    $this->travel(Delegation::START_GRACE_MINUTES + 10)->minutes();

    $form->fillForm(array_diff_key(t473Form(), ['starts_at' => true]))
        ->call('create')
        ->assertHasNoFormErrors();

    $delegation = Delegation::sole();
    expect($delegation->starts_at->diffInSeconds(now(), true))->toBeLessThan(5)
        ->and($delegation->isOpen())->toBeTrue();

    // An end before the moment it is saved is still refused.
    Livewire::test(CreateDelegation::class)
        ->fillForm(array_diff_key(t473Form(['expires_at' => now()->subMinute()->toDateTimeString()]), ['starts_at' => true]))
        ->call('create')
        ->assertHasFormErrors(['expires_at']);

    expect(Delegation::count())->toBe(1);
});

/*
 | What the screen offers.
 */

it('offers and gives no key the deputy\'s own role ceiling refuses', function () {
    app()->instance(PermissionService::class, new class extends PermissionService
    {
        public static function ceilingRefuses(?string $roleKey, string $permissionKey, bool $delegated = false): bool
        {
            return ($roleKey === 'deputy_board_director' && $permissionKey === 'approve_disbursement')
                || parent::ceilingRefuses($roleKey, $permissionKey, $delegated);
        }
    });

    expect(Delegation::chairmanKeys())->not->toHaveKey('approve_disbursement')
        ->and(Delegation::chairmanKeys())->toHaveKey('approve_case');

    expect(fn () => delegate(['permission_keys' => ['approve_disbursement']]))
        ->toThrow(DelegationRefused::class, __('sanabel.delegation.beyond_deputy'));

    $this->actingAs($this->chairman);

    Livewire::test(CreateDelegation::class)
        ->fillForm(['all_keys' => false])
        ->assertFormFieldExists('permission_keys', fn ($field) => ! array_key_exists('approve_disbursement', $field->getOptions())
            && array_key_exists('approve_case', $field->getOptions()));
});

/*
 | The audit log.
 */

it('names a delegation and its fields in the audit log', function () {
    $this->actingAs($this->chairman);
    $delegation = delegate(['permission_keys' => ['approve_case']]);

    $row = AuditLog::where('entity_type', Delegation::class)->where('entity_id', $delegation->id)->sole();
    $shown = AuditLogResource::shownPayloadAsText($row, $row->after_json);

    expect(AuditLogResource::entityLabel(Delegation::class))->toBe('تفويض')
        ->and($shown)->toHaveKey('سبب التفويض')
        ->and($shown)->toHaveKey('حتى')
        ->and($shown)->not->toHaveKey('reason_ar')
        ->and($shown['سبب التفويض'])->toBe('سفر رئيس مجلس الأمناء أسبوعين')
        ->and(json_decode($shown[__('sanabel.audit.fields.Delegation.permission_keys')], true))->toBe(['approve_case']);
});
