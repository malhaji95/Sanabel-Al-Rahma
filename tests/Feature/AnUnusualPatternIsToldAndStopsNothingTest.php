<?php

use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\BehaviourAlertResource;
use App\Filament\Resources\BehaviourAlertResource\Pages\ListBehaviourAlerts;
use App\Filament\Resources\BeneficiaryResource\Pages\CreateBeneficiary;
use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\BehaviourAlert;
use App\Models\Beneficiary;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Services\DuplicateService;
use App\Services\FieldFamilySync;
use App\Services\UnusualBehaviour;
use Database\Seeders\RoleAndPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 | T-437 — phase two, item 25: «تنبيه عند سلوك غير معتاد».
 |
 | Ours: alert when one account searches by national ID many times in an hour,
 | and when one delegate opens many new files in a day; the alert stops
 | nothing. Theirs: «اعتمد. ولكن نحتاج خيار إيقافه إذا لاحظنا أنه عمل مضر.»
 |
 | So: told once per account per window, to the security desk, with a count
 | and an id and nothing else; and an authorised person may stop the account
 | from the alert, with a written reason, every session ended, on the record,
 | and undone by switching the account back on.
 */

beforeEach(function () {
    seedCore();

    Setting::put('security_alert_roles', ['oversight_director']);
    Setting::put('unusual_national_id_searches_per_hour', 3);
    Setting::put('unusual_new_files_per_day', 3);
    Setting::forgetLoaded();

    // Mid-hour and mid-day, so a test's own few seconds stay in one window.
    $this->travelTo(Carbon::parse('2026-12-10 10:20:00'));

    $this->region = regionWithRates();
    $this->village = placeIn($this->region, 'village');
    $this->desk = userWithRole('oversight_director');
    $this->admin = userWithRole('admin');
    // T-472 — the account that stops: the executive director, not the
    // technical account.
    $this->stopper = userWithRole('executive_director');
    $this->asker = userWithRole('association');
    $this->case = publishedCase($this->region);
});

function lookUp(User $asker, ?string $nationalId = null): void
{
    app(DuplicateService::class)->coordinationLookup($nationalId ?? '99999999999', $asker);
}

function unusualSent(string $template): int
{
    return AppNotification::where('template_key', $template)->where('channel', 'in_app')->count();
}

function alertsScreen(User $user)
{
    passTwoFactor();
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return Livewire::test(ListBehaviourAlerts::class);
}

function raiseSearchAlert(User $asker): BehaviourAlert
{
    // T-450 — one past the threshold of 3.
    foreach (range(1, 4) as $ignored) {
        lookUp($asker);
    }

    return BehaviourAlert::withoutGlobalScopes()->where('user_id', $asker->id)->latest('id')->firstOrFail();
}

// ── Told, once ─────────────────────────────────────────────────────────────

it('says nothing up to the threshold, tells the desk once when it is passed, and not again in the window', function () {
    lookUp($this->asker);
    lookUp($this->asker, $this->case->national_id_encrypted);
    lookUp($this->asker);

    // T-450 — reaching the threshold is not passing it.
    expect(BehaviourAlert::withoutGlobalScopes()->count())->toBe(0)
        ->and(unusualSent('unusual_national_id_searches'))->toBe(0);

    lookUp($this->asker);

    $alert = BehaviourAlert::withoutGlobalScopes()->sole();

    expect($alert->user_id)->toBe($this->asker->id)
        ->and($alert->rule)->toBe('national_id_searches')
        ->and($alert->count)->toBe(4)
        ->and($alert->threshold)->toBe(3)
        ->and($alert->window_start->format('Y-m-d H:i'))->toBe('2026-12-10 10:00')
        ->and($alert->window_end->format('Y-m-d H:i'))->toBe('2026-12-10 11:00')
        ->and(AppNotification::where('template_key', 'unusual_national_id_searches')
            ->where('recipient_id', $this->desk->id)->where('channel', 'in_app')->count())->toBe(1);

    lookUp($this->asker);
    lookUp($this->asker);

    expect(BehaviourAlert::withoutGlobalScopes()->count())->toBe(1)
        ->and(unusualSent('unusual_national_id_searches'))->toBe(1);
});

it('counts the duplicate checks of the API, the field sync and the form as searches too', function () {
    // T-450 — the third check passes a threshold of two.
    Setting::put('unusual_national_id_searches_per_hour', 2);
    Setting::forgetLoaded();

    $delegate = userWithRole('delegate', ['region_id' => $this->village->id]);
    $checks = fn () => AuditLog::where('action', 'national_id_checked')->where('actor_id', $delegate->id)->count();

    // The registration form's own duplicate rule.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    Livewire::actingAs($delegate)
        ->test(CreateBeneficiary::class)
        ->fillForm(['national_id_encrypted' => $this->case->national_id_encrypted])
        ->call('create')
        ->assertHasFormErrors(['national_id_encrypted']);

    expect($checks())->toBe(1);

    // The API's create.
    $this->actingAs($delegate, 'sanctum')->postJson('/api/cases', [
        'national_id' => '22222222222', 'first_name' => 'عدنان', 'father_name' => 'محمود',
        'family_name' => 'الحوراني', 'region_id' => $this->village->id, 'support_type' => 'monthly',
    ])->assertCreated();

    expect($checks())->toBe(2)
        ->and(BehaviourAlert::withoutGlobalScopes()->count())->toBe(0);

    // The field sync, refused by name because the family is already filed.
    expect(fn () => app(FieldFamilySync::class)->sync([
        'client_uuid' => (string) Str::uuid(),
        'values' => ['beneficiaries' => ['national_id_encrypted' => $this->case->national_id_encrypted]],
        'rows' => [],
    ], $delegate))->toThrow(RuntimeException::class, __('sanabel.field.already_filed', [
        'file' => $this->case->file_number,
    ]));

    expect($checks())->toBe(3);

    $alert = BehaviourAlert::withoutGlobalScopes()->sole();

    expect($alert->user_id)->toBe($delegate->id)
        ->and($alert->rule)->toBe('national_id_searches')
        ->and($alert->region_id)->toBe($this->village->id);
});

it('does not count saving an edit that keeps the number, and counts one that changes it', function () {
    $officer = userWithRole('case_officer', ['region_id' => $this->region->id]);
    $file = familyOf($this->region, adults: 1, children: 1);
    passTwoFactor();
    $this->actingAs($officer);

    $checks = fn () => AuditLog::where('action', 'national_id_checked')->count();

    Livewire::test(EditBeneficiary::class, ['record' => $file->getRouteKey()])
        ->fillForm(['first_name' => 'سامر'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($checks())->toBe(0);

    Livewire::test(EditBeneficiary::class, ['record' => $file->getRouteKey()])
        ->fillForm(['national_id_encrypted' => '01020304050'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($checks())->toBe(1);
});

it('never carries the number, the name, or anything but a count and an id', function () {
    $nationalId = $this->case->national_id_encrypted;

    app(DuplicateService::class)->existingFile($nationalId, $this->asker);
    lookUp($this->asker, $nationalId);
    lookUp($this->asker, $nationalId);
    lookUp($this->asker, $nationalId);

    $checked = AuditLog::where('action', 'national_id_checked')->sole();
    $alert = BehaviourAlert::withoutGlobalScopes()->sole();
    $sent = AppNotification::where('template_key', 'unusual_national_id_searches')->get();

    expect($checked->entity_id)->toBe($this->case->id)
        ->and($checked->after_json)->toBe(['found' => true])
        ->and($checked->risk)->toBe('normal')
        ->and($sent)->not->toBeEmpty();

    $written = json_encode([
        $checked->before_json, $checked->after_json, $alert->getAttributes(), $sent->pluck('payload_json')->all(),
    ], JSON_UNESCAPED_UNICODE);

    expect($written)->not->toContain($nationalId)
        ->and($written)->not->toContain($this->case->first_name)
        ->and($written)->not->toContain($this->asker->name);

    foreach ($sent as $row) {
        expect(array_keys($row->payload_json))->toEqualCanonicalizing(['count', 'id'])
            ->and($row->payload_json['id'])->toBe($alert->id);
    }
});

// ── New files ──────────────────────────────────────────────────────────────

it('tells the desk when one delegate opens many new files in a day, and not for another role', function () {
    $delegate = userWithRole('delegate', ['region_id' => $this->village->id]);
    $officer = userWithRole('case_officer', ['region_id' => $this->region->id]);

    $this->actingAs($officer);
    foreach (range(1, 4) as $ignored) {
        Beneficiary::factory()->create(['region_id' => $this->village->id]);
    }

    expect(BehaviourAlert::withoutGlobalScopes()->count())->toBe(0);

    $this->actingAs($delegate);
    Beneficiary::factory()->create(['region_id' => $this->village->id]);
    $this->travelTo(Carbon::parse('2026-12-10 17:45:00'));
    Beneficiary::factory()->create(['region_id' => $this->village->id]);
    Beneficiary::factory()->create(['region_id' => $this->village->id]);

    // T-450 — three files is the threshold, not past it.
    expect(BehaviourAlert::withoutGlobalScopes()->count())->toBe(0);

    Beneficiary::factory()->create(['region_id' => $this->village->id]);
    Beneficiary::factory()->create(['region_id' => $this->village->id]);

    $alert = BehaviourAlert::withoutGlobalScopes()->sole();

    expect($alert->user_id)->toBe($delegate->id)
        ->and($alert->rule)->toBe('new_files')
        ->and($alert->count)->toBe(4)
        ->and($alert->window_start->format('Y-m-d H:i'))->toBe('2026-12-10 00:00')
        ->and(unusualSent('unusual_new_files'))->toBe(1);
});

it('turns each rule off at zero', function () {
    Setting::put('unusual_national_id_searches_per_hour', 0);
    Setting::put('unusual_new_files_per_day', 0);
    Setting::forgetLoaded();

    foreach (range(1, 5) as $ignored) {
        lookUp($this->asker);
    }

    $this->actingAs(userWithRole('delegate', ['region_id' => $this->village->id]));
    foreach (range(1, 5) as $ignored) {
        Beneficiary::factory()->create(['region_id' => $this->village->id]);
    }

    expect(BehaviourAlert::withoutGlobalScopes()->count())->toBe(0)
        ->and(AppNotification::where('template_key', 'like', 'unusual_%')->count())->toBe(0);
});

it('stops nothing by itself', function () {
    $delegate = userWithRole('delegate', ['region_id' => $this->village->id]);
    raiseSearchAlert($delegate);

    expect($delegate->fresh()->is_active)->toBeTrue();

    // Still answered, and still allowed to file a family.
    expect(app(DuplicateService::class)->coordinationLookup('99999999999', $delegate)['registered'])->toBeFalse();

    $this->actingAs($delegate, 'sanctum')->postJson('/api/cases', [
        'national_id' => '33333333333', 'first_name' => 'عدنان', 'father_name' => 'محمود',
        'family_name' => 'الحوراني', 'region_id' => $this->village->id, 'support_type' => 'monthly',
    ])->assertCreated();
});

it('opens a new window on the next hour', function () {
    raiseSearchAlert($this->asker);

    $this->travelTo(Carbon::parse('2026-12-10 11:05:00'));
    raiseSearchAlert($this->asker);

    $alerts = BehaviourAlert::withoutGlobalScopes()->orderBy('id')->get();

    expect($alerts)->toHaveCount(2)
        ->and($alerts[1]->window_start->format('H:i'))->toBe('11:00')
        ->and(unusualSent('unusual_national_id_searches'))->toBe(2);
});

it('keeps the alert when nobody is named to hear it, and sends nothing', function () {
    Setting::put('security_alert_roles', []);
    Setting::forgetLoaded();

    raiseSearchAlert($this->asker);

    expect(BehaviourAlert::withoutGlobalScopes()->count())->toBe(1)
        ->and(AppNotification::where('template_key', 'like', 'unusual_%')->count())->toBe(0);
});

// ── Stopping the account ───────────────────────────────────────────────────

it('stops the account from the alert, with a reason, every session ended, on the record', function () {
    config(['session.driver' => 'database']);

    $alert = raiseSearchAlert($this->asker);
    $token = $this->asker->remember_token;
    $this->asker->createToken('field');

    foreach ([$this->asker->id, $this->desk->id] as $userId) {
        DB::table('sessions')->insert([
            'id' => Str::random(40), 'user_id' => $userId, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => now()->timestamp,
        ]);
    }

    alertsScreen($this->stopper)
        ->callTableAction('suspend', $alert, ['suspend_reason_ar' => 'بحث متكرر عن أرقام لا تخص عمله.'])
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('sanabel.unusual.suspended'));

    $subject = $this->asker->fresh();
    $alert->refresh();

    expect($subject->is_active)->toBeFalse()
        ->and($subject->remember_token)->not->toBe($token)
        ->and($subject->tokens()->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $subject->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $this->desk->id)->count())->toBe(1)
        ->and($alert->suspended_by)->toBe($this->stopper->id)
        ->and($alert->suspended_at)->not->toBeNull()
        ->and($alert->suspend_reason_ar)->toBe('بحث متكرر عن أرقام لا تخص عمله.');

    $updated = AuditLog::where('entity_type', User::class)->where('entity_id', $subject->id)
        ->where('action', 'updated')->latest('id')->first();
    $named = AuditLog::where('action', 'account_suspended')->sole();

    expect($updated?->actor_id)->toBe($this->stopper->id)
        ->and($updated->after_json['is_active'] ?? null)->toBeFalse()
        ->and($named->actor_id)->toBe($this->stopper->id)
        ->and($named->entity_type)->toBe(BehaviourAlert::class)
        ->and($named->entity_id)->toBe($alert->id)
        ->and($named->reason_ar)->toBe('بحث متكرر عن أرقام لا تخص عمله.');

    // And whatever request it makes next is turned away.
    $this->app['auth']->forgetGuards();
    $this->actingAs($subject)
        ->postJson('/api/coordination/lookup', ['national_id' => '99999999999'])
        ->assertStatus(401);
});

it('refuses the stop without the key, without a reason, and a second time', function () {
    $alert = raiseSearchAlert($this->asker);
    $service = app(UnusualBehaviour::class);

    foreach ([userWithRole('council'), $this->desk] as $user) {
        expect($user->can('suspend', $alert))->toBeFalse($user->role->key);
        expect(fn () => $service->suspend($alert, $user, 'سبب'))
            ->toThrow(RuntimeException::class, __('sanabel.unusual.errors.not_permitted'));
    }

    $this->actingAs($this->stopper);

    expect(fn () => $service->suspend($alert, $this->stopper, '   '))
        ->toThrow(RuntimeException::class, __('sanabel.unusual.errors.reason_required'));

    expect($this->asker->fresh()->is_active)->toBeTrue()
        ->and($alert->fresh()->suspended_at)->toBeNull();

    // The database refuses a stop with no reason on any other way in.
    // (Inside its own savepoint, so the test's transaction survives it.)
    expect(fn () => DB::transaction(fn () => DB::table('behaviour_alerts')->where('id', $alert->id)->update([
        'suspended_at' => now(), 'suspended_by' => $this->stopper->id, 'suspend_reason_ar' => ' ',
    ])))->toThrow(QueryException::class);

    $service->suspend($alert, $this->stopper, 'بحث متكرر.');

    expect($this->stopper->can('suspend', $alert->fresh()))->toBeFalse();
    expect(fn () => $service->suspend($alert->fresh(), $this->stopper, 'مرة ثانية.'))
        ->toThrow(RuntimeException::class, __('sanabel.unusual.errors.already_suspended'));

    // A second alert about an account already stopped cannot stop it again.
    $other = BehaviourAlert::withoutGlobalScopes()->create([
        'user_id' => $this->asker->id, 'rule' => 'national_id_searches',
        'window_start' => now()->addHour()->startOfHour(), 'window_end' => now()->addHours(2)->startOfHour(),
        'count' => 4, 'threshold' => 3,
    ]);

    expect(fn () => $service->suspend($other, $this->stopper, 'مرة ثالثة.'))
        ->toThrow(RuntimeException::class, __('sanabel.unusual.errors.already_inactive'));
});

it('is undone by switching the account back on, and the alert keeps what happened', function () {
    $alert = raiseSearchAlert($this->asker);

    $this->actingAs($this->stopper);
    app(UnusualBehaviour::class)->suspend($alert, $this->stopper, 'بحث متكرر.');

    $this->asker->fresh()->update(['is_active' => true]);

    $this->app['auth']->forgetGuards();
    $this->actingAs($this->asker->fresh())
        ->postJson('/api/coordination/lookup', ['national_id' => '99999999999'])
        ->assertOk();

    $alert->refresh();

    expect($alert->suspended_by)->toBe($this->stopper->id)
        ->and($alert->suspend_reason_ar)->toBe('بحث متكرر.');
});

// ── The screen ─────────────────────────────────────────────────────────────

it('opens the alerts to the audit-log overseers, keeps a delegate out, and hides the stop from council', function () {
    $alert = raiseSearchAlert($this->asker);

    foreach ([$this->desk, $this->admin, userWithRole('council'), userWithRole('board_director')] as $user) {
        expect($user->can('viewAny', BehaviourAlert::class))->toBeTrue($user->role->key);
    }

    alertsScreen($this->desk)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$alert])
        ->assertTableActionHidden('suspend', $alert);

    alertsScreen(userWithRole('council'))
        ->assertCanSeeTableRecords([$alert])
        ->assertTableActionHidden('suspend', $alert);

    // T-472 — the technical account reads the alert and stops nobody.
    alertsScreen($this->admin)->assertTableActionHidden('suspend', $alert);
    alertsScreen($this->stopper)->assertTableActionVisible('suspend', $alert);

    $delegate = userWithRole('delegate', ['region_id' => $this->village->id]);
    expect($delegate->can('viewAny', BehaviourAlert::class))->toBeFalse();

    passTwoFactor();
    $this->actingAs($delegate)->get(BehaviourAlertResource::getUrl('index'))->assertForbidden();
});

it('shows a region-limited reader only the alerts of its own region', function () {
    $otherRegion = regionWithRates();
    $here = userWithRole('delegate', ['region_id' => $this->village->id]);
    $there = userWithRole('delegate', ['region_id' => placeIn($otherRegion, 'village')->id]);

    $mine = raiseSearchAlert($here);
    $theirs = raiseSearchAlert($there);

    $supervisor = userWithRole('area_supervisor', ['region_id' => placeIn($this->region, 'area')->id]);
    grantPermission($supervisor, 'manage_users');

    alertsScreen($supervisor)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs]);
});

it('lists what the alert counted, without the number', function () {
    $alert = raiseSearchAlert($this->asker);

    $rows = BehaviourAlertResource::detailRows($alert);

    expect($rows)->toHaveCount(4)
        ->and($rows[0]['result'])->toBe(__('sanabel.unusual.not_found'));

    alertsScreen($this->desk)
        ->mountTableAction('details', $alert)
        ->assertSee(__('sanabel.unusual.not_found'))
        ->assertDontSee('99999999999');
});

// ── T-450 — the review ─────────────────────────────────────────────────────

it('starts at sixty searches an hour and forty new files a day, and tells only past them', function () {
    expect(config('sanabel.setting_defaults.unusual_national_id_searches_per_hour'))->toBe(60)
        ->and(config('sanabel.setting_defaults.unusual_new_files_per_day'))->toBe(40);

    // No row stored: the default speaks.
    DB::table((new Setting)->getTable())
        ->whereIn('key', ['unusual_national_id_searches_per_hour', 'unusual_new_files_per_day'])->delete();
    Setting::forgetLoaded();

    expect(UnusualBehaviour::threshold('national_id_searches'))->toBe(60)
        ->and(UnusualBehaviour::threshold('new_files'))->toBe(40);

    foreach (range(1, 60) as $ignored) {
        lookUp($this->asker);
    }

    expect(BehaviourAlert::withoutGlobalScopes()->count())->toBe(0);

    lookUp($this->asker);

    $alert = BehaviourAlert::withoutGlobalScopes()->sole();

    expect($alert->count)->toBe(61)
        ->and($alert->threshold)->toBe(60);
});

it('gives the stop to the chairman, the executive director and his deputy, not to manage_users alone, nor to a read-only reader', function () {
    $alert = raiseSearchAlert($this->asker);

    $holders = collect(RoleAndPermissionSeeder::matrix(Permission::pluck('key')->all()))
        ->filter(fn (array $grants) => isset($grants['suspend_account']))
        ->keys()->sort()->values()->all();

    // T-472 — «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء والمدير
    // التنفيذي ونائبه فقط».
    expect($holders)->toBe(['board_director', 'deputy_executive_director', 'executive_director']);

    foreach ($holders as $roleKey) {
        $user = userWithRole($roleKey);

        expect($user->can('viewAny', BehaviourAlert::class))->toBeTrue($roleKey)
            ->and($user->can('suspend', $alert))->toBeTrue($roleKey);
    }

    $deputyChair = userWithRole('deputy_board_director');
    expect($deputyChair->can('viewAny', BehaviourAlert::class))->toBeTrue()
        ->and($deputyChair->can('suspend', $alert))->toBeFalse();

    // The key, not the users screen's key, is what stops an account.
    $supervisor = userWithRole('area_supervisor', ['region_id' => placeIn($this->region, 'area')->id]);
    grantPermission($supervisor, 'manage_users');

    expect($supervisor->can('suspend', $alert))->toBeFalse();
    expect(fn () => app(UnusualBehaviour::class)->suspend($alert, $supervisor, 'سبب'))
        ->toThrow(RuntimeException::class, __('sanabel.unusual.errors.not_permitted'));

    // A read-only reader given the key by a matrix edit still stops nobody.
    $council = userWithRole('council');
    grantPermission($council, 'suspend_account');

    expect($council->can('suspend', $alert))->toBeFalse();
    expect(fn () => app(UnusualBehaviour::class)->suspend($alert, $council, 'سبب'))
        ->toThrow(RuntimeException::class, __('sanabel.unusual.errors.not_permitted'));

    // The executive director, from the screen.
    $director = userWithRole('executive_director');

    alertsScreen($director)
        ->assertCanSeeTableRecords([$alert])
        ->callTableAction('suspend', $alert, ['suspend_reason_ar' => 'بحث متكرر.'])
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('sanabel.unusual.suspended'));

    expect($this->asker->fresh()->is_active)->toBeFalse()
        ->and($alert->fresh()->suspended_by)->toBe($director->id);
});

it('does not let anyone stop their own account from an alert about it', function () {
    $director = userWithRole('executive_director');
    $alert = raiseSearchAlert($director);

    expect($director->can('suspend', $alert))->toBeFalse();

    $this->actingAs($director);

    expect(fn () => app(UnusualBehaviour::class)->suspend($alert, $director, 'سبب'))
        ->toThrow(RuntimeException::class, __('sanabel.unusual.errors.own_account'));

    expect($director->fresh()->is_active)->toBeTrue()
        ->and($alert->fresh()->suspended_at)->toBeNull();

    alertsScreen($director)->assertTableActionHidden('suspend', $alert);

    // Somebody else holding the key may.
    expect(userWithRole('deputy_executive_director')->can('suspend', $alert))->toBeTrue();
});

it('shows in the details only the file numbers the reader may open', function () {
    $otherVillage = placeIn(regionWithRates(), 'village');
    $delegate = userWithRole('delegate', ['region_id' => $this->village->id]);

    $this->actingAs($delegate);
    $here = collect(range(1, 3))->map(fn () => Beneficiary::factory()->create(['region_id' => $this->village->id]));
    $there = Beneficiary::factory()->create(['region_id' => $otherVillage->id]);

    $alert = BehaviourAlert::withoutGlobalScopes()->where('rule', 'new_files')->sole();

    $supervisor = userWithRole('area_supervisor', ['region_id' => $this->village->ancestorOfType('area')->id]);
    grantPermission($supervisor, 'manage_users');

    $this->actingAs($supervisor);
    $results = collect(BehaviourAlertResource::detailRows($alert))->pluck('result');

    expect($results)->toHaveCount(4)
        ->and($results->take(3)->all())->toBe($here->pluck('file_number')->all())
        ->and($results->last())->toBe('—');

    alertsScreen($supervisor)
        ->mountTableAction('details', $alert)
        ->assertSee($here->first()->file_number)
        ->assertDontSee($there->file_number);

    // A reader with the whole organisation sees all four.
    $this->actingAs($this->admin);
    expect(collect(BehaviourAlertResource::detailRows($alert))->pluck('result')->last())->toBe($there->file_number);
});

it('lets the audit screen pick out the duplicate checks and the stops', function () {
    passTwoFactor();
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $options = Livewire::test(ListAuditLogs::class)->instance()->getTable()->getFilter('action')->getOptions();

    expect($options)->toHaveKey('national_id_checked', __('sanabel.audit.actions.national_id_checked'))
        ->and($options)->toHaveKey('account_suspended', __('sanabel.audit.actions.account_suspended'));
});
