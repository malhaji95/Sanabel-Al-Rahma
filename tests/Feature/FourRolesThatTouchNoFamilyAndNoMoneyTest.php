<?php

use App\Filament\Pages\FundLedgerPage;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\BeneficiaryResource;
use App\Filament\Resources\ComplaintResource;
use App\Filament\Resources\DonationResource;
use App\Filament\Resources\ExceptionalAccessResource;
use App\Filament\Resources\ShariaReferralResource;
use App\Filament\Resources\ShariaReferralResource\Pages\CreateShariaReferral;
use App\Filament\Resources\ShariaReferralResource\Pages\ListShariaReferrals;
use App\Filament\Resources\ShariaReferralResource\Pages\ViewShariaReferral;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\BreakGlassGrant;
use App\Models\Campaign;
use App\Models\Complaint;
use App\Models\ExceptionalAccess;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\ShariaReferral;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\SecurityAlerts;
use Database\Seeders\RoleAndPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
 | T-432 — phase two, item 17. «موافقين على إضافة الأدوار الأربعة، مع مراعاة
 | التالي: موظف الشكاوى: استقبال الشكاوى وإحالتها ومتابعتها حتى الإغلاق.
 | اللجنة الشرعية: الاطلاع على المسائل المحالة إليها وتوثيق الرأي والقرارات
 | الشرعية. مسؤول حماية البيانات: مراقبة الوصول للبيانات ومتابعة مخالفات
 | الخصوصية. حساب الربط التقني: حساب مستقل لكل مزود بصلاحيات محدودة حسب طبيعة
 | الربط. مع عدم منح هذه الأدوار صلاحيات تعديل ملفات الأسر أو تنفيذ العمليات
 | المالية، وتوثيق إجراءاتها ضمن السجل الرقابي، وإضافتها إلى مصفوفة الصلاحيات».
 */

const T432_FAMILY_AND_MONEY = [
    'view_full_case', 'create_case', 'edit_draft', 'upload_media', 'record_visit', 'recommend',
    'approve_case', 'request_change', 'approve_change', 'merge_duplicates', 'suspend_graduate',
    'verify_payment', 'donate', 'confirm_delivery', 'confirm_disbursement', 'raise_disbursement_order',
    'approve_disbursement', 'execute_disbursement', 'reconcile_disbursement', 'manage_distribution',
];

beforeEach(function () {
    seedCore();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    $this->region = regionWithRates();
    $this->officer = userWithRole('complaints_officer');
    $this->committee = userWithRole('sharia_committee');
    $this->dpo = userWithRole('data_protection_officer');
    $this->integration = userWithRole('integration');
    $this->executive = userWithRole('executive_director');
});

function t432Grants(string $roleKey): array
{
    return Role::with('permissions')->where('key', $roleKey)->firstOrFail()
        ->permissions->mapWithKeys(fn ($p) => [$p->key => $p->pivot->scope])->sort()->all();
}

function t432Referral(User $by, array $attributes = []): ShariaReferral
{
    test()->actingAs($by);

    return ShariaReferral::create(array_merge([
        'subject_ar' => 'حكم صرف الزكاة على سداد دين',
        'body_ar' => 'أسرة مدينة بإيجار متأخر، فهل يجوز سداده من مال الزكاة؟',
    ], $attributes));
}

// ── The roles and the matrix ────────────────────────────────────────────────

it('seeds the four roles with their Arabic names and exactly their keys', function () {
    foreach (['complaints_officer', 'sharia_committee', 'data_protection_officer', 'integration'] as $key) {
        expect(Role::where('key', $key)->value('name_ar'))->toBe(__('sanabel.role_names.'.$key));
    }

    expect(t432Grants('complaints_officer'))->toBe(['handle_complaint' => 'all'])
        ->and(t432Grants('sharia_committee'))->toBe(['record_sharia_opinion' => 'all'])
        ->and(t432Grants('data_protection_officer'))->toBe([])
        ->and(t432Grants('integration'))->toBe([])
        ->and(Role::where('key', 'data_protection_officer')->value('is_read_only'))->toBeTrue()
        ->and(Role::where('key', 'integration')->value('is_read_only'))->toBeFalse()
        ->and(t432Grants('executive_director')['refer_to_sharia'] ?? null)->toBe('all')
        ->and(t432Grants('deputy_executive_director')['refer_to_sharia'] ?? null)->toBe('all');
})->group('AUTH-01');

it('re-runs on production additively: no row lost, no name changed, no account moved', function () {
    $treasurer = t432Grants('treasurer');
    $supervisor = t432Grants('data_supervisor');
    $roles = Role::count();
    $permissions = Permission::count();
    $user = userWithRole('treasurer');

    (new RoleAndPermissionSeeder)->run();
    (new RoleAndPermissionSeeder)->run();

    expect(Role::count())->toBe($roles)
        ->and(Permission::count())->toBe($permissions)
        ->and(t432Grants('treasurer'))->toBe($treasurer)
        ->and(t432Grants('data_supervisor'))->toBe($supervisor)
        ->and($user->fresh()->role->key)->toBe('treasurer')
        ->and(Role::where('key', 'oversight_director')->value('name_ar'))->toBe('مدير لجنة الرقابة والتدقيق')
        ->and(Role::where('key', 'council')->value('name_ar'))->toBe('مجلس الأمناء')
        ->and(Role::where('key', 'executive_director')->value('name_ar'))->toBe('المدير التنفيذي');
})->group('AUTH-01');

it('gives none of the four a family key or a money key', function () {
    foreach ([$this->officer, $this->committee, $this->dpo, $this->integration] as $user) {
        foreach (T432_FAMILY_AND_MONEY as $key) {
            expect($user->can_($key))->toBeFalse("{$user->role->key} must not hold {$key}");
        }
    }
})->group('AUTH-01');

it('holds the ceiling against a matrix edit and against a broken glass', function () {
    grantPermission($this->officer, 'edit_draft');
    grantPermission($this->integration, 'create_case');

    Setting::put('break_glass_roles', ['executive_director']);
    Setting::forgetLoaded();
    $grant = [
        'user_id' => $this->committee->getKey(),
        'permission_key' => 'approve_case',
        'reason_ar' => 'اختبار سقف الدور',
        'granted_by' => $this->executive->getKey(),
        'starts_at' => now(),
        'expires_at' => now()->addHours(2),
    ];

    // T-448 — refused at the grant, and a row written past it opens nothing.
    expect(fn () => BreakGlassGrant::create($grant))->toThrow(RuntimeException::class);
    DB::table('break_glass_grants')->insert($grant + ['created_at' => now(), 'updated_at' => now()]);

    expect($this->officer->can_('edit_draft'))->toBeFalse()
        ->and($this->integration->can_('create_case'))->toBeFalse()
        ->and($this->committee->fresh()->can_('approve_case'))->toBeFalse()
        // Each role's own key still works.
        ->and($this->officer->can_('handle_complaint'))->toBeTrue()
        ->and($this->committee->can_('record_sharia_opinion'))->toBeTrue();
})->group('AUTH-01');

it('lets three of them into the staff panel and the integration account into none', function () {
    foreach ([$this->officer, $this->committee, $this->dpo] as $user) {
        expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue($user->role->key);
    }

    foreach (['admin', 'association', 'provider'] as $panel) {
        expect($this->integration->canAccessPanel(Filament::getPanel($panel)))->toBeFalse($panel);
    }
})->group('AUTH-01');

it('opens to each role exactly the screens its work is on', function () {
    $expected = [
        'complaints_officer' => [ComplaintResource::class],
        'sharia_committee' => [ShariaReferralResource::class],
        'data_protection_officer' => [AuditLogResource::class, ExceptionalAccessResource::class],
    ];

    foreach ([$this->officer, $this->committee, $this->dpo] as $user) {
        $this->actingAs($user);

        $open = collect(Filament::getPanel('admin')->getResources())
            ->filter(fn (string $resource) => $resource::canAccess())
            ->sort()->values()->all();

        expect($open)->toBe($expected[$user->role->key], $user->role->key);
    }
})->group('AUTH-01');

it('appears in the permission matrix for review', function () {
    $roles = app(PermissionService::class)->matrix()['roles']->pluck('key');

    expect($roles)->toContain('complaints_officer', 'sharia_committee', 'data_protection_officer', 'integration')
        ->and(app(PermissionService::class)->roleSheet('data_protection_officer')['read_only'])->toBeTrue();
})->group('AUTH-01');

// ── The complaints officer ──────────────────────────────────────────────────

it('lets the complaints officer receive, refer and follow a complaint to closed, on the record', function () {
    $this->actingAs($this->officer);
    $owner = userWithRole('executive_director');

    expect($this->officer->can('create', Complaint::class))->toBeTrue();

    $ticket = Complaint::factory()->create(['category' => 'service']);
    expect($this->officer->can('view', $ticket))->toBeTrue()
        ->and($this->officer->can('update', $ticket))->toBeTrue();

    $ticket->update(['owner_id' => $owner->id, 'status' => 'assigned']);
    $ticket->update(['status' => 'in_progress']);
    $ticket->update(['status' => 'resolved', 'resolution_ar' => 'عولجت.']);
    $ticket->update(['status' => 'closed']);

    expect($ticket->fresh()->status)->toBe('closed')
        ->and(AuditLog::where('entity_type', Complaint::class)->where('entity_id', $ticket->id)
            ->where('actor_id', $this->officer->id)->where('action', 'updated')->count())->toBe(4);
})->group('AUTH-01');

it('keeps the confidential ticket and the ticket about him away from the complaints officer', function () {
    $this->actingAs($this->officer);

    $confidential = Complaint::factory()->create(['category' => Complaint::CONFIDENTIAL_CATEGORY, 'is_confidential' => true]);
    $aboutHim = Complaint::factory()->create(['against_user_id' => $this->officer->id]);
    $ordinary = Complaint::factory()->create();

    expect($this->officer->can('view', $ordinary))->toBeTrue()
        ->and($this->officer->can('view', $confidential))->toBeFalse()
        ->and($this->officer->can('update', $confidential))->toBeFalse()
        ->and($this->officer->can('view', $aboutHim))->toBeFalse()
        ->and($this->officer->can('create', Beneficiary::class))->toBeFalse()
        ->and($this->officer->can('update', familyOf($this->region)))->toBeFalse()
        ->and(DonationResource::canAccess())->toBeFalse();
})->group('AUTH-01');

// ── The data protection officer ─────────────────────────────────────────────

it('lets the data protection officer read the logs and the exceptions, and sign nothing', function () {
    $this->actingAs($this->dpo);
    $officer = userWithRole('case_officer');

    Setting::put('break_glass_roles', ['executive_director']);
    Setting::forgetLoaded();
    $grant = BreakGlassGrant::create([
        'user_id' => $officer->getKey(),
        'permission_key' => 'approve_disbursement',
        'reason_ar' => 'صرف عاجل',
        'granted_by' => $this->executive->getKey(),
        'starts_at' => now()->subHours(3),
        'expires_at' => now()->subHour(),
    ]);
    $access = ExceptionalAccess::findOrFail('break_glass-'.$grant->id);

    expect($this->dpo->can('viewAny', AuditLog::class))->toBeTrue()
        ->and($this->dpo->can('viewAny', ExceptionalAccess::class))->toBeTrue()
        ->and($this->dpo->can('review', $access))->toBeFalse()
        ->and($this->dpo->can('viewAny', Beneficiary::class))->toBeFalse()
        ->and($this->dpo->can('view', familyOf($this->region)))->toBeFalse();
})->group('AUTH-01');

it('lets the data protection officer extract one file\'s story, and writes that he did', function () {
    $family = familyOf($this->region);
    $this->actingAs($this->dpo);

    Livewire::test(ListAuditLogs::class)
        ->filterTable('file', ['file_number' => $family->file_number])
        ->callAction('export')
        ->assertFileDownloaded();

    expect(AuditLog::where('action', 'exported')->where('actor_id', $this->dpo->id)->count())->toBe(1);
})->group('AUTH-01');

it('lists the risk flags for him without the family file, and no confidential complaint row', function () {
    $family = familyOf($this->region);
    $flag = AuditLog::create([
        'actor_id' => null, 'action' => 'risk_flag_raised',
        'entity_type' => Beneficiary::class, 'entity_id' => $family->id,
        'before_json' => null, 'after_json' => ['reasons' => ['shared_phone']],
    ]);
    $other = AuditLog::where('action', 'created')->where('entity_type', Beneficiary::class)->firstOrFail();

    $this->actingAs($this->executive);
    $confidential = Complaint::factory()->create(['category' => Complaint::CONFIDENTIAL_CATEGORY, 'is_confidential' => true]);
    $hiddenRow = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $confidential->id)->firstOrFail();

    $this->actingAs($this->dpo);

    Livewire::test(ListAuditLogs::class)
        ->filterTable('action', 'risk_flag_raised')
        ->assertCanSeeTableRecords([$flag])
        ->assertCanNotSeeTableRecords([$other]);

    Livewire::test(ListAuditLogs::class)
        ->assertCanNotSeeTableRecords([$hiddenRow]);
})->group('AUTH-01');

it('makes him a security alert recipient only once the association names the role', function () {
    expect(app(SecurityAlerts::class)->recipients())->not->toContain($this->dpo->id);

    Setting::put('security_alert_roles', ['data_protection_officer']);
    Setting::forgetLoaded();

    expect(app(SecurityAlerts::class)->recipients())->toContain($this->dpo->id);

    $this->actingAs(userWithRole('admin'));
    Livewire::test(ManageSettings::class)
        ->assertFormFieldExists('security_alert_roles', fn ($field) => array_key_exists('data_protection_officer', $field->getOptions()));
})->group('AUTH-01');

// ── The integration account ─────────────────────────────────────────────────

it('refuses the integration token every family and money route', function () {
    expect($this->integration->role?->key)->toBe('integration');

    Sanctum::actingAs($this->integration);

    $this->getJson('/api/cases')->assertForbidden();
    $this->postJson('/api/cases', [])->assertForbidden();
    $this->postJson('/api/coordination/lookup', ['national_id' => '01234567890'])->assertForbidden();
    $this->postJson('/api/visits/sync', ['visits' => []])->assertForbidden();
    $this->postJson('/api/donor/donations', [])->assertForbidden();
})->group('AUTH-01');

// ── The sharia committee ────────────────────────────────────────────────────

it('lets the directors and the chairman refer a question, on the record', function () {
    $family = familyOf($this->region);

    $referral = t432Referral($this->executive, ['linked_type' => Beneficiary::class, 'linked_id' => $family->id]);

    expect($referral->fresh()->status)->toBe('open')
        ->and($referral->referred_by)->toBe($this->executive->id)
        ->and(AuditLog::where('entity_type', ShariaReferral::class)->where('entity_id', $referral->id)
            ->where('action', 'created')->exists())->toBeTrue();

    foreach (['executive_director', 'deputy_executive_director', 'board_director'] as $role) {
        expect(userWithRole($role)->can('create', ShariaReferral::class))->toBeTrue($role);
    }

    // T-473 — the chairman's deputy, only under a delegation from him.
    foreach (['deputy_board_director', 'admin', 'council', 'complaints_officer', 'data_protection_officer', 'sharia_committee', 'delegate', 'integration'] as $role) {
        expect(userWithRole($role)->can('create', ShariaReferral::class))->toBeFalse($role);
    }
})->group('AUTH-01');

it('refers through the screen, linking only what the referrer may open', function () {
    $campaign = Campaign::factory()->create();
    $this->actingAs($this->executive);

    Livewire::test(CreateShariaReferral::class)
        ->fillForm([
            'subject_ar' => 'حكم توجيه فائض حملة',
            'body_ar' => 'فاض من الحملة مبلغ، فهل يُصرف في غرضٍ آخر؟',
            'linked_kind' => 'campaign',
            'linked_id' => $campaign->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $referral = ShariaReferral::latest('id')->firstOrFail();

    expect($referral->linked_type)->toBe(Campaign::class)
        ->and($referral->linked_id)->toBe($campaign->id)
        ->and($referral->referred_by)->toBe($this->executive->id);
})->group('AUTH-01');

it('lets a committee member read and answer once, and nobody change the question', function () {
    $referral = t432Referral($this->executive);
    $answered = t432Referral($this->executive);

    $this->actingAs($this->committee);
    $answered->recordOpinion($this->committee, 'يجوز بشروطه.');

    Livewire::test(ListShariaReferrals::class)
        ->assertCanSeeTableRecords([$referral, $answered]);

    expect($this->committee->can('opine', $referral))->toBeTrue();

    $referral->recordOpinion($this->committee, '  لا يجوز إلا بإذن الأسرة.  ');
    $referral->refresh();

    expect($referral->status)->toBe('answered')
        ->and($referral->opinion_ar)->toBe('لا يجوز إلا بإذن الأسرة.')
        ->and($referral->opinion_by)->toBe($this->committee->id)
        ->and($referral->opined_at)->not->toBeNull()
        ->and(AuditLog::where('entity_type', ShariaReferral::class)->where('entity_id', $referral->id)
            ->where('action', 'updated')->where('actor_id', $this->committee->id)->exists())->toBeTrue();

    // Once.
    expect(fn () => $referral->recordOpinion($this->committee, 'رأي ثانٍ'))
        ->toThrow(RuntimeException::class, __('sanabel.sharia_referral.already_answered'));
    expect(fn () => $referral->forceFill(['opinion_ar' => 'رأي معدل'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.sharia_referral.opinion_locked'));

    // The question is fixed.
    $open = t432Referral($this->executive);
    expect(fn () => $open->update(['body_ar' => 'نص آخر']))
        ->toThrow(RuntimeException::class, __('sanabel.sharia_referral.question_locked'))
        ->and($this->committee->can('update', $open))->toBeFalse()
        ->and($this->executive->can('update', $open))->toBeFalse();
})->group('AUTH-01');

it('keeps the answer the committee\'s: not the chairman\'s, not the referrer\'s', function () {
    $chairman = userWithRole('board_director');
    $referral = t432Referral($chairman);

    expect($chairman->can_('record_sharia_opinion'))->toBeTrue()
        ->and($chairman->can('opine', $referral))->toBeFalse()
        ->and($this->executive->can('opine', $referral))->toBeFalse();

    expect(fn () => DB::table('sharia_referrals')->where('id', $referral->id)->update([
        'status' => 'answered', 'opinion_ar' => 'رأي', 'opinion_by' => $chairman->id, 'opined_at' => now(),
    ]))->toThrow(QueryException::class);
})->group('AUTH-01');

it('shows the committee the file number and nothing of the family behind it', function () {
    $family = familyOf($this->region);
    $referral = t432Referral($this->executive, ['linked_type' => Beneficiary::class, 'linked_id' => $family->id]);

    $this->actingAs($this->committee);

    expect($this->committee->can('view', $family))->toBeFalse();

    Livewire::test(ViewShariaReferral::class, ['record' => $referral->getRouteKey()])
        ->assertSee($family->file_number)
        ->assertSee(__('sanabel.sharia_referral.linked_note'))
        ->assertDontSee($family->first_name)
        ->assertDontSee($family->national_id_encrypted)
        ->assertDontSee(BeneficiaryResource::getUrl('view', ['record' => $family]));
})->group('AUTH-01');

it('writes the rules of a referral into the database', function () {
    $referral = t432Referral($this->executive);
    $row = fn (array $over) => array_merge([
        'subject_ar' => 'موضوع', 'body_ar' => 'نص', 'referred_by' => $this->executive->id,
        'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
    ], $over);

    foreach ([
        ['status' => 'closed'],
        ['status' => 'answered'],
        ['linked_type' => 'App\\Models\\User', 'linked_id' => $this->executive->id],
        ['linked_type' => Beneficiary::class],
        ['subject_ar' => '   '],
    ] as $bad) {
        expect(fn () => DB::transaction(fn () => DB::table('sharia_referrals')->insert($row($bad))))
            ->toThrow(QueryException::class);
    }

    expect($referral->exists)->toBeTrue();
})->group('AUTH-01');

it('does not link a confidential complaint, and links an ordinary one', function () {
    $this->actingAs($this->executive);
    $confidential = Complaint::factory()->create(['category' => Complaint::CONFIDENTIAL_CATEGORY, 'is_confidential' => true]);
    $ordinary = Complaint::factory()->create();

    expect(ShariaReferralResource::linkOptions('complaint', ''))
        ->toHaveKey($ordinary->id)
        ->not->toHaveKey($confidential->id);

    expect(fn () => t432Referral($this->executive, ['linked_type' => Complaint::class, 'linked_id' => $confidential->id]))
        ->toThrow(RuntimeException::class, __('sanabel.sharia_referral.link_not_allowed'));

    $linked = t432Referral($this->executive, ['linked_type' => Complaint::class, 'linked_id' => $ordinary->id]);

    expect($linked->linkedReference())->toBe($ordinary->reference_no);
})->group('AUTH-01');

it('keeps the list away from a region-limited account, whatever it is granted', function () {
    $supervisor = userWithRole('area_supervisor', ['region_id' => $this->region->id]);
    grantPermission($supervisor, 'refer_to_sharia');

    expect($supervisor->can('viewAny', ShariaReferral::class))->toBeFalse()
        ->and($supervisor->can('create', ShariaReferral::class))->toBeFalse();
})->group('AUTH-01');

it('hard-deletes nothing and withdraws nothing', function () {
    $referral = t432Referral($this->executive);

    expect(in_array(SoftDeletes::class, class_uses_recursive(ShariaReferral::class), true))->toBeTrue();

    foreach (['board_director', 'admin', 'executive_director', 'sharia_committee'] as $role) {
        $user = userWithRole($role);
        expect($user->can('delete', $referral))->toBeFalse($role)
            ->and($user->can('forceDelete', $referral))->toBeFalse($role);
    }
})->group('AUTH-01');

// ── T-448 — the ceiling is every key, not only the writes ───────────────────

it('refuses a broken glass to a family file for each of the four, at the grant and at the door', function () {
    Setting::put('break_glass_roles', ['executive_director']);
    Setting::forgetLoaded();

    foreach ([$this->officer, $this->committee, $this->dpo, $this->integration] as $user) {
        $grant = [
            'user_id' => $user->getKey(),
            'permission_key' => 'view_full_case',
            'reason_ar' => 'اختبار سقف الدور',
            'granted_by' => $this->executive->getKey(),
            'starts_at' => now(),
            'expires_at' => now()->addHours(2),
        ];

        expect(fn () => BreakGlassGrant::create($grant))
            ->toThrow(RuntimeException::class, __('sanabel.break_glass.outside_role_ceiling'));

        // A row written past the model still opens nothing.
        DB::table('break_glass_grants')->insert($grant + ['created_at' => now(), 'updated_at' => now()]);

        expect($user->fresh()->can_('view_full_case'))->toBeFalse($user->role->key)
            ->and(app(PermissionService::class)->scopeFor($user->fresh(), 'view_full_case'))->toBeNull();
    }

    // Each role's own key is still grantable: the ceiling is not a wall.
    expect(BreakGlassGrant::create([
        'user_id' => $this->officer->getKey(),
        'permission_key' => 'handle_complaint',
        'reason_ar' => 'اختبار',
        'granted_by' => $this->executive->getKey(),
        'starts_at' => now(),
        'expires_at' => now()->addHour(),
    ])->exists)->toBeTrue();

    $family = familyOf($this->region);

    Sanctum::actingAs($this->integration->fresh());

    $this->getJson('/api/cases/'.$family->getKey())->assertForbidden();
})->group('AUTH-01');

it('holds a read key given by a matrix edit to the ceiling, on the door and on the matrix page', function () {
    grantPermission($this->officer, 'view_full_case');
    grantPermission($this->dpo, 'view_reports');

    expect($this->officer->can_('view_full_case'))->toBeFalse()
        ->and($this->dpo->can_('view_reports'))->toBeFalse()
        ->and($this->officer->can('view', familyOf($this->region)))->toBeFalse();

    $sheet = app(PermissionService::class)->roleSheet('complaints_officer');
    $names = collect($sheet['held']['read'])->pluck('name_ar');

    expect($names)->not->toContain(__('sanabel.permissions.keys.view_full_case', [], 'ar'))
        ->and(collect($sheet['held']['write'])->pluck('name_ar')->all())
        ->toBe([__('sanabel.permissions.keys.handle_complaint', [], 'ar')])
        ->and(app(PermissionService::class)->roleSheet('data_protection_officer')['held'])
        ->toBe(['write' => [], 'read' => []]);
})->group('AUTH-01');

it('refuses an answer with no text at all, written past the model', function () {
    $referral = t432Referral($this->executive);

    expect(fn () => DB::transaction(fn () => DB::table('sharia_referrals')->where('id', $referral->id)->update([
        'status' => 'answered',
        'opinion_ar' => null,
        'opinion_by' => $this->committee->id,
        'opined_at' => now(),
    ])))->toThrow(QueryException::class);

    expect(fn () => DB::transaction(fn () => DB::table('sharia_referrals')->insert([
        'subject_ar' => 'موضوع', 'body_ar' => 'نص', 'referred_by' => $this->executive->id,
        'status' => 'answered', 'opinion_ar' => null, 'opinion_by' => $this->committee->id,
        'opined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class);

    expect($referral->fresh()->status)->toBe('open');
})->group('AUTH-01');

it('names the roles and the keys in Arabic whatever the locale the seeder runs under', function () {
    app('translator')->setFallback('en');
    app()->setLocale('en');

    (new RoleAndPermissionSeeder)->run();

    expect(Role::where('key', 'complaints_officer')->value('name_ar'))->toBe(__('sanabel.role_names.complaints_officer', [], 'ar'))
        ->and(Role::where('key', 'complaints_officer')->value('name_ar'))->not->toBe('sanabel.role_names.complaints_officer')
        ->and(Permission::where('key', 'view_full_case')->value('name_ar'))->toBe(__('sanabel.permissions.keys.view_full_case', [], 'ar'))
        ->and(Permission::where('key', 'view_full_case')->value('name_ar'))->not->toBe('sanabel.permissions.keys.view_full_case');
})->group('AUTH-01');

it('lets the chairman\'s deputy into the staff panel, and the deputy executive director into the fund ledger', function () {
    $deputyChair = userWithRole('deputy_board_director');
    $deputyExec = userWithRole('deputy_executive_director');

    expect($deputyChair->canAccessPanel(Filament::getPanel('admin')))->toBeTrue();

    $this->actingAs($deputyExec);

    expect(FundLedgerPage::canAccess())->toBeTrue();
})->group('AUTH-01');
