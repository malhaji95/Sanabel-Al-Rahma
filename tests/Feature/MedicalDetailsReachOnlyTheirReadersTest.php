<?php

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Filament\Resources\BeneficiaryResource\Pages\ViewBeneficiary;
use App\Filament\Resources\BeneficiaryResource\RelationManagers\DocumentsRelationManager;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\HealthRecord;
use App\Models\HouseholdMember;
use App\Models\Media;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Visit;
use App\Services\FieldFamilySync;
use App\Services\MediaService;
use App\Services\MedicalAccess;
use Database\Seeders\RoleAndPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Livewire\livewire;

/*
 | T-433 — phase two, item 20. «تظهر التفاصيل الطبية لمسؤول الحالة ومدير
 | ومسؤولي المسار الصحي ضمن نطاق اختصاصهم، وللمندوب ومشرف المنطقة بالنسبة
 | للحالات التي قاموا بدراستها أو مراجعتها ولا تزال ضمن مسؤوليتهم او التى تم
 | توجيها لهم فقط. أما بقية الأدوار فتظهر لها البيانات الضرورية حسب اختصاصها،
 | مع فصل صلاحيات الاطلاع والتعديل والاعتماد وتوثيقها ضمن السجل الرقابي».
 */

const T433_MEDICINE = 'أنسولين طويل المفعول';
const T433_DOCTOR = 'د. سامر الحلبي';
const T433_ILLNESS = 'ربو تحسسي مزمن';

beforeEach(function () {
    seedCore();
    passTwoFactor();
    Storage::fake(config('sanabel.media_disk'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->region = regionWithRates();
    $this->village = placeIn($this->region, 'village');
    $this->officer = userWithRole('case_officer');
});

function t433Grants(string $roleKey): array
{
    return Role::with('permissions')->where('key', $roleKey)->firstOrFail()
        ->permissions->mapWithKeys(fn ($p) => [$p->key => $p->pivot->scope])->sort()->all();
}

/** A family with one health record and one member with a chronic illness, created by nobody. */
function t433Family(array $attributes = []): Beneficiary
{
    auth()->logout();

    $family = familyOf(test()->region, adults: 2, children: 1, attributes: $attributes);

    HealthRecord::factory()->create([
        'beneficiary_id' => $family->id,
        'condition' => array_key_first(__('sanabel.health.conditions')),
        'medicines_ar' => T433_MEDICINE,
        'doctor_name_ar' => T433_DOCTOR,
        'treatment_place_ar' => 'مشفى درعا الوطني',
        'ongoing_treatment' => true,
    ]);

    HouseholdMember::where('beneficiary_id', $family->id)->first()
        ->forceFill(['has_chronic_illness' => true, 'chronic_illness_ar' => T433_ILLNESS])->save();

    return Beneficiary::withoutGlobalScopes()->find($family->id);
}

function t433Delegate(): User
{
    return userWithRole('delegate', ['region_id' => test()->village->id]);
}

// ── The keys and who holds them ─────────────────────────────────────────────

it('gives the medical keys to the readers item 20 names, and to nobody through «all»', function () {
    foreach (['case_officer', 'health_path_manager', 'health_path_officer', 'delegate', 'area_supervisor', 'deputy_area_supervisor'] as $key) {
        expect(t433Grants($key))->toHaveKey('view_medical_details');
    }

    foreach (['board_director', 'deputy_board_director', 'executive_director', 'data_supervisor', 'oversight_director', 'council', 'admin'] as $key) {
        expect(t433Grants($key))->not->toHaveKey('view_medical_details', "{$key} must not read medical details")
            ->and(t433Grants($key))->not->toHaveKey('edit_medical_details');
    }

    expect(t433Grants('health_path_manager'))->toBe(['view_full_case' => 'all', 'view_medical_details' => 'area'])
        ->and(t433Grants('health_path_officer'))->toBe(['view_full_case' => 'all', 'view_medical_details' => 'area'])
        ->and(Role::where('key', 'health_path_manager')->value('name_ar'))->toBe('مدير المسار الصحي')
        ->and(Role::where('key', 'health_path_officer')->value('name_ar'))->toBe('مسؤول المسار الصحي')
        ->and(t433Grants('case_officer')['edit_medical_details'])->toBe('area')
        ->and(t433Grants('delegate')['view_medical_details'])->toBe('own')
        // The chairman keeps everything else he held. T-442 — less the
        // family's activation link, which item 15 gave to two roles only.
        ->and(count(t433Grants('board_director')))->toBe(Permission::count() - 3);

    $panel = Filament::getPanel('admin');

    expect(userWithRole('health_path_officer')->canAccessPanel($panel))->toBeTrue()
        ->and(userWithRole('health_path_manager')->canAccessPanel($panel))->toBeTrue();
})->group('AUTH-01');

it('re-runs the seeder without moving a role or a grant', function () {
    $roles = Role::count();
    $officer = t433Grants('case_officer');
    $chairman = t433Grants('board_director');

    (new RoleAndPermissionSeeder)->run();
    (new RoleAndPermissionSeeder)->run();

    expect(Role::count())->toBe($roles)
        ->and(t433Grants('case_officer'))->toBe($officer)
        ->and(t433Grants('board_director'))->toBe($chairman);
})->group('AUTH-01');

it('keeps the edit key a write, so the read-only board types nothing even when given it', function () {
    $council = userWithRole('council');
    grantPermission($council, 'view_medical_details');
    grantPermission($council, 'edit_medical_details');

    $family = t433Family();

    expect(MedicalAccess::canView($council, $family))->toBeTrue()
        ->and(MedicalAccess::canEdit($council, $family))->toBeFalse()
        ->and(MedicalAccess::canEdit($council, null))->toBeFalse();
})->group('AUTH-01');

// ── Whose files ─────────────────────────────────────────────────────────────

it('shows the case officer and the health path every file they open, and edits only for the officer', function () {
    $family = t433Family(['status' => 'published']);
    $health = userWithRole('health_path_officer');

    expect(MedicalAccess::canView($this->officer, $family))->toBeTrue()
        ->and(MedicalAccess::canEdit($this->officer, $family))->toBeTrue()
        ->and(MedicalAccess::canView($health, $family))->toBeTrue()
        ->and(MedicalAccess::canEdit($health, $family))->toBeFalse()
        ->and(MedicalAccess::canView(userWithRole('board_director'), $family))->toBeFalse()
        ->and(MedicalAccess::canView(userWithRole('executive_director'), $family))->toBeFalse();
})->group('AUTH-01');

it('shows a delegate only the files they studied or that wait on them, while still in their village', function () {
    $delegate = t433Delegate();

    $unrelated = t433Family(['status' => 'published']);
    expect(MedicalAccess::canView($delegate, $unrelated))->toBeFalse()
        ->and(MedicalAccess::canEdit($delegate, $unrelated))->toBeFalse();

    // Waiting for a visit in their village.
    $waiting = t433Family(['status' => 'pending_visit']);
    expect(MedicalAccess::canView($delegate, $waiting))->toBeTrue();

    // A draft is not handed over yet.
    expect(MedicalAccess::canView($delegate, t433Family(['status' => 'draft'])))->toBeFalse();

    // Opened by them.
    expect(MedicalAccess::canView($delegate, t433Family(['status' => 'published', 'created_by' => $delegate->id])))->toBeTrue();

    // Verified by them in the field.
    $verified = t433Family(['status' => 'published', 'field_verified_by' => $delegate->id]);
    expect(MedicalAccess::canView($delegate, $verified))->toBeTrue();

    // Visited by them.
    $visited = t433Family(['status' => 'published']);
    expect(MedicalAccess::canView($delegate, $visited))->toBeFalse();
    Visit::factory()->create(['beneficiary_id' => $visited->id, 'delegate_id' => $delegate->id]);
    expect(MedicalAccess::canView($delegate, $visited->fresh()))->toBeTrue();

    // Moved to another village: the file is no longer theirs.
    $delegate->update(['region_id' => placeIn(regionWithRates(), 'village')->id]);
    $delegate = $delegate->fresh();

    expect(MedicalAccess::canView($delegate, $visited->fresh()))->toBeFalse()
        ->and(MedicalAccess::canView($delegate, $verified->fresh()))->toBeFalse();
})->group('AUTH-01');

it('shows the area supervisor the files they endorsed or that wait for their endorsement', function () {
    $supervisor = userWithRole('area_supervisor', ['region_id' => placeIn($this->region, 'area')->id]);
    $delegate = t433Delegate();

    $unrelated = t433Family(['status' => 'published']);
    $waiting = t433Family(['status' => 'verified', 'field_verified_by' => $delegate->id]);
    $endorsed = t433Family(['status' => 'published', 'endorsed_by' => $supervisor->id]);

    expect(MedicalAccess::canView($supervisor, $unrelated))->toBeFalse()
        ->and(MedicalAccess::canView($supervisor, $waiting))->toBeTrue()
        ->and(MedicalAccess::canView($supervisor, $endorsed))->toBeTrue();
})->group('AUTH-01');

// ── The file screen ─────────────────────────────────────────────────────────

it('never puts the diagnosis, the medicines or the illness on the page of a reader without the key', function () {
    $family = t433Family(['status' => 'published']);
    $this->actingAs(userWithRole('data_supervisor'));

    $page = livewire(ViewBeneficiary::class, ['record' => $family->getRouteKey()])->assertSuccessful();
    $state = json_encode($page->get('data'), JSON_UNESCAPED_UNICODE);

    expect($page->html())->not->toContain(T433_MEDICINE)
        ->and($page->html())->not->toContain(T433_DOCTOR)
        ->and($page->html())->not->toContain(T433_ILLNESS)
        ->and($page->html())->toContain(__('sanabel.health.details_restricted'))
        ->and($page->html())->not->toContain(__('sanabel.health.doctor_name_ar'))
        ->and($page->html())->not->toContain(__('sanabel.household_member.chronic_illness_ar'))
        ->and($state)->not->toContain(T433_MEDICINE)
        ->and($state)->not->toContain(T433_DOCTOR)
        ->and($state)->not->toContain(T433_ILLNESS)
        // The bands are still there.
        ->and(collect($page->get('data.healthRecords'))->first()['severity_band'] ?? null)->toBe(25);

    $read = AuditLog::where('action', 'read')->where('entity_type', Beneficiary::class)->sole();

    expect($read->after_json)->not->toHaveKey('medical_details');
})->group('AUTH-01');

it('shows them to the case officer, and writes that on the read row', function () {
    $family = t433Family(['status' => 'published']);
    $this->actingAs($this->officer);

    $page = livewire(ViewBeneficiary::class, ['record' => $family->getRouteKey()])->assertSuccessful();

    $state = json_encode($page->get('data'), JSON_UNESCAPED_UNICODE);

    expect($state)->toContain(T433_MEDICINE)
        ->and($state)->toContain(T433_DOCTOR)
        ->and($state)->toContain(T433_ILLNESS)
        ->and($page->html())->toContain(__('sanabel.health.doctor_name_ar'))
        ->and($page->html())->toContain(__('sanabel.household_member.chronic_illness_ar'))
        ->and($page->html())->not->toContain(__('sanabel.health.details_restricted'));

    $read = AuditLog::where('action', 'read')->where('entity_type', Beneficiary::class)->sole();

    expect($read->after_json['medical_details'] ?? null)->toBeTrue()
        ->and($read->after_json['file_number'])->toBe($family->file_number);
})->group('AUTH-01');

it('keeps the stored details when a reader without the key saves the file', function () {
    $family = t433Family(['status' => 'approved', 'approved_at' => now()->subDay()]);
    $this->actingAs(userWithRole('data_supervisor'));

    livewire(EditBeneficiary::class, ['record' => $family->getRouteKey()])
        ->assertSuccessful()
        ->call('save')
        ->assertHasNoFormErrors();

    $record = HealthRecord::where('beneficiary_id', $family->id)->sole();
    $member = HouseholdMember::where('beneficiary_id', $family->id)->where('has_chronic_illness', true)->sole();

    expect($record->medicines_ar)->toBe(T433_MEDICINE)
        ->and($record->doctor_name_ar)->toBe(T433_DOCTOR)
        ->and($record->treatment_place_ar)->toBe('مشفى درعا الوطني')
        ->and($member->chronic_illness_ar)->toBe(T433_ILLNESS);
})->group('AUTH-01');

// ── The other doors ─────────────────────────────────────────────────────────

it('leaves a member\'s illness out of the internal API for a reader without the key', function () {
    $family = t433Family(['status' => 'published']);

    $members = $this->actingAs(userWithRole('executive_director'), 'sanctum')
        ->getJson('/api/cases/'.$family->id)->assertOk()->json('data.members');

    expect(json_encode($members, JSON_UNESCAPED_UNICODE))->not->toContain(T433_ILLNESS)
        ->and($members[0])->not->toHaveKey('chronic_illness_ar');

    $members = $this->actingAs($this->officer, 'sanctum')
        ->getJson('/api/cases/'.$family->id)->assertOk()->json('data.members');

    expect(json_encode($members, JSON_UNESCAPED_UNICODE))->toContain(T433_ILLNESS);
})->group('AUTH-01');

it('refuses a medical paper to a reader without the key, and writes the refusal down', function () {
    $family = t433Family(['status' => 'published']);
    $paper = app(MediaService::class)->store(
        UploadedFile::fake()->create('report.pdf', 40, 'application/pdf'),
        $family,
        'medical',
        $this->officer,
    );
    $supervisor = userWithRole('data_supervisor');

    $this->actingAs($supervisor);

    livewire(DocumentsRelationManager::class, ['ownerRecord' => $family, 'pageClass' => EditBeneficiary::class])
        ->assertTableActionHidden('open', $paper);

    $this->get(route('family.document', $paper))->assertForbidden();

    $refused = AuditLog::where('entity_type', Media::class)->where('action', 'read')->sole();

    expect($refused->result)->toBe('refused')
        ->and($refused->actor_id)->toBe($supervisor->id)
        ->and($refused->reason_ar)->toBe(__('sanabel.health.details_restricted'));

    $this->actingAs($this->officer)->get(route('family.document', $paper))->assertRedirect();
})->group('AUTH-01');

it('masks the medical details in the audit log and its extract for a reader without the key', function () {
    $family = t433Family(['status' => 'published']);

    $this->actingAs($this->officer);
    $record = HealthRecord::create([
        'beneficiary_id' => $family->id, 'severity_band' => 50, 'economic_impact_band' => 25,
        'care_burden_band' => 0, 'monthly_medical_cost' => 0, 'currency' => 'SYP',
        'medicines_ar' => T433_MEDICINE, 'doctor_name_ar' => T433_DOCTOR,
    ]);
    $row = AuditLog::where('entity_type', HealthRecord::class)->where('entity_id', $record->id)->where('action', 'created')->sole();

    // The officer reads it as it was written.
    expect(AuditLogResource::shownPayload($row, $row->after_json)['medicines_ar'])->toBe(T433_MEDICINE);

    $this->actingAs(userWithRole('oversight_director'));
    $hidden = __('sanabel.audit.medical_hidden');
    $shown = AuditLogResource::shownPayload($row, $row->after_json);

    expect($shown['medicines_ar'])->toBe($hidden)
        ->and($shown['doctor_name_ar'])->toBe($hidden)
        ->and($shown['severity_band'])->toBe(50);

    $csv = base64_decode(Livewire::test(ListAuditLogs::class)
        ->filterTable('request_id', ['request_id' => $row->request_id])
        ->callAction('export')
        ->assertFileDownloaded()
        ->effects['download']['content']);

    expect($csv)->not->toContain(T433_MEDICINE)
        ->and($csv)->not->toContain(T433_DOCTOR)
        ->and($csv)->toContain($hidden);
})->group('AUTH-01');

it('gives the field application no medical boxes for an account without the key, and keeps none it sends', function () {
    $names = fn (User $user) => collect($this->actingAs($user, 'sanctum')->getJson('/api/field/form')->assertOk()->json('steps'))
        ->pluck('groups')->flatten(1)->pluck('fields')->flatten(1)->pluck('name');

    $chairman = userWithRole('board_director');
    $delegate = t433Delegate();

    expect($names($chairman))->not->toContain('medicines_ar')
        ->and($names($chairman))->not->toContain('chronic_illness_ar')
        ->and($names($chairman))->toContain('severity_band')
        ->and($names($delegate))->toContain('medicines_ar')
        ->and($names($delegate))->toContain('chronic_illness_ar');

    $payload = [
        'client_uuid' => (string) Str::uuid(),
        'values' => [
            'beneficiaries' => [
                'national_id_encrypted' => '01020304050',
                'first_name' => 'عدنان', 'father_name' => 'محمود', 'family_name' => 'الحوراني',
                'region_id' => $this->village->id,
                'privacy_policy_seen' => true, 'privacy_consent' => true,
            ],
            'housing' => ['housing_type' => 'rented'],
        ],
        'rows' => ['health_records' => [['severity_band' => 25, 'medicines_ar' => T433_MEDICINE, 'doctor_name_ar' => T433_DOCTOR]]],
    ];

    $family = app(FieldFamilySync::class)->sync($payload, $chairman);
    $stored = HealthRecord::where('beneficiary_id', $family->id)->sole();

    expect($stored->severity_band)->toBe(25)
        ->and($stored->medicines_ar)->toBeNull()
        ->and($stored->doctor_name_ar)->toBeNull();
})->group('AUTH-01');
