<?php

use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Filament\Resources\DisbursementOrderResource\Pages\EditDisbursementOrder;
use App\Filament\Resources\DisbursementOrderResource\RelationManagers\DisbursementsRelationManager;
use App\Filament\Resources\DisbursementResource\Pages\ListDisbursements;
use App\Models\AppNotification;
use App\Models\Beneficiary;
use App\Models\Disbursement;
use App\Models\HouseholdMember;
use App\Models\Media;
use App\Models\Region;
use App\Services\CaseService;
use App\Services\DisbursementService;
use App\Services\DuplicateService;
use App\Services\FamilyNames;
use App\Services\MediaService;
use App\Services\NeedEngine;
use App\Services\NotificationService;
use App\Services\ScoreService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 | T-484 — «أثناء إضافة الحالات واجهتنا مشكلة في تسجيل الأيتام القاصرين…
 | ويكون الأطفال تحت رعاية الجد أو الجدة أو العم أو العمة أو الخال أو
 | الخالة، وبالنظام الحالي لا يمكن الصرف مباشرة لمن هم دون 18 عاماً», 15
 | December.
 |
 | No new kind of file: the adult caretaker is the applicant, the orphans are
 | members with the kinship they have to the applicant, «معال» (T-482) says
 | who is in the need, and one person sits in one live file.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
});

function careEditPage(Beneficiary $case)
{
    return Livewire\Livewire::actingAs(userWithRole('case_officer'))
        ->test(EditBeneficiary::class, ['record' => $case->getRouteKey()]);
}

function careSync(array $values, array $members = [], ?Region $village = null)
{
    $village ??= placeIn(test()->region, 'village');
    $delegate = userWithRole('delegate', ['region_id' => $village->id]);

    return test()->actingAs($delegate, 'sanctum')->postJson('/api/field/families/sync', ['families' => [[
        'client_uuid' => (string) Str::uuid(),
        'reached_step' => 10,
        'values' => [
            'beneficiaries' => array_merge([
                'national_id_encrypted' => (string) fake()->unique()->numerify('###########'),
                'first_name' => 'فاطمة',
                'father_name' => 'محمود',
                'family_name' => 'الحوراني',
                'region_id' => $village->id,
                'birth_date' => now()->subYears(62)->toDateString(),
                'privacy_policy_seen' => true,
                'privacy_consent' => true,
            ], $values),
            'housing' => ['housing_type' => 'rented'],
        ],
        'rows' => ['household_members' => $members],
    ]]]);
}

/** The key of a member's row on the edit page. */
function careRowKey($page, HouseholdMember $member): string
{
    return (string) collect($page->get('data.members'))
        ->search(fn ($row) => (int) ($row['id'] ?? 0) === $member->id);
}

const T484_ID = '12345678901';

// ── B. Kinship ──────────────────────────────────────────────────────────

it('offers the new kinships on the desk and the field form, and saves them from both', function () {
    $new = ['grandson', 'granddaughter', 'brothers_son', 'brothers_daughter', 'sisters_son', 'sisters_daughter',
        'paternal_uncle', 'paternal_aunt', 'maternal_uncle', 'maternal_aunt', 'grandfather', 'grandmother'];

    expect(array_keys(__('sanabel.relation')))->toContain(...$new)->toContain('other');

    // The desk: a grandmother's file, and her grandson's row.
    $case = familyOf($this->region, adults: 1, children: 1, attributes: ['gender' => 'female']);
    $child = $case->members()->sole();
    $page = careEditPage($case);
    $key = careRowKey($page, $child);

    $page->set("data.members.{$key}.relation", 'grandson')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($child->refresh()->relation)->toBe('grandson')
        ->and($child->gender)->toBe('male');

    // The field.
    careSync([], [
        memberRow(['relation' => 'granddaughter', 'gender' => 'female', 'birth_year' => (int) date('Y') - 9, 'person_class' => 'child']),
        memberRow(['relation' => 'maternal_aunt', 'gender' => 'female', 'birth_year' => (int) date('Y') - 40]),
    ])->assertCreated()->assertJsonPath('refused', []);

    expect(Beneficiary::withoutGlobalScopes()->where('source', 'field')->sole()->members()->pluck('relation')->sort()->values()->all())
        ->toBe(['granddaughter', 'maternal_aunt']);

    // The field form's own lists.
    $village = placeIn($this->region, 'village');
    $this->actingAs(userWithRole('delegate', ['region_id' => $village->id]), 'sanctum')
        ->getJson('/api/field/form')
        ->assertOk()
        ->assertJsonPath('lists.relation.grandson', 'حفيد')
        ->assertJsonPath('lists.relation.maternal_aunt', 'خالة')
        ->assertJsonPath('lists.applicant_capacity.minors_caretaker', __('sanabel.applicant_capacity.minors_caretaker'));

});

it('asks the surname of a grandchild, a nephew and an uncle rather than copying the head’s', function () {
    foreach (['grandson', 'granddaughter', 'brothers_son', 'sisters_daughter', 'paternal_uncle', 'other'] as $relation) {
        expect(FamilyNames::surnameIsInherited($relation, 'male'))->toBeFalse()
            ->and(FamilyNames::surnameFor($relation, 'الحوراني', 'male'))->toBeNull();
    }

    expect(FamilyNames::surnameIsInherited('son', 'male'))->toBeTrue();
});

it('counts in the orphans factor a grandson the researcher marked «يتيم»', function () {
    // A grandfather keeping his son's boy: the head is a man, so the rule
    // that reads a widow's children cannot mark him; the researcher does.
    $case = familyOf($this->region, adults: 1, children: 1, attributes: ['gender' => 'male', 'marital_status' => 'married']);
    $boy = $case->members()->sole();
    $boy->forceFill(['relation' => 'grandson', 'gender' => 'male'])->save();

    $vOf = function () use ($case) {
        $need = app(NeedEngine::class)->compute($case->refresh());

        return app(ScoreService::class)->compute($case, $need);
    };

    $before = $vOf();

    $page = careEditPage($case);
    $key = careRowKey($page, $boy);

    $page->set("data.members.{$key}.is_orphan", true)->call('save')->assertHasNoFormErrors();

    expect($boy->refresh()->is_orphan)->toBeTrue();

    $after = $vOf();

    expect($after['factors']['V'] - $before['factors']['V'])
        ->toEqualWithDelta($after['snapshot']['weights']['V_orphans'], 0.0001);

    // A son of the same man is not the researcher's to mark: the rule
    // decides it from the head's widowhood, and he is not one.
    $boy->forceFill(['relation' => 'son', 'is_orphan' => false])->save();
    $page = careEditPage($case);
    $page->set("data.members.{$key}.is_orphan", true)->call('save');

    expect($boy->refresh()->is_orphan)->toBeFalse();
});

// ── C. The applicant as caretaker ───────────────────────────────────────

it('saves «صفة صاحب الطلب» from the desk and from the field, «مستحق للدعم» when not chosen', function () {
    $case = familyOf($this->region, adults: 1, children: 2);

    expect($case->refresh()->applicant_capacity)->toBe('in_need');

    careEditPage($case)
        ->assertFormFieldExists('applicant_capacity')
        ->set('data.applicant_capacity', 'minors_caretaker')
        ->set('data.counted_in_need', false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($case->refresh()->receivesForMinors())->toBeTrue()
        ->and($case->counted_in_need)->toBeFalse()
        ->and($case->householdSize())->toBe(2);

    careSync(['applicant_capacity' => 'minors_caretaker', 'counted_in_need' => false], [
        memberRow(['relation' => 'brothers_son', 'birth_year' => (int) date('Y') - 8, 'person_class' => 'child']),
    ])->assertCreated()->assertJsonPath('refused', []);

    expect(Beneficiary::withoutGlobalScopes()->where('source', 'field')->sole()->applicant_capacity)->toBe('minors_caretaker');
});

it('does not approve a caretaker’s file before the proof of care is among its documents', function () {
    $director = userWithRole('executive_director');
    $case = familyOf($this->region, adults: 1, children: 2, attributes: [
        'status' => 'pending_approval', 'applicant_capacity' => 'minors_caretaker',
    ]);
    declaresNoTie($director, $case);

    expect(fn () => app(CaseService::class)->approve($case, $director))
        ->toThrow(RuntimeException::class, __('sanabel.cases.caretaker_proof_missing'));

    expect($case->refresh()->status)->toBe('pending_approval');

    app(MediaService::class)->store(transferProof(), $case, 'guardianship_proof', userWithRole('case_officer'));

    expect(app(CaseService::class)->approve($case->refresh(), $director)->status)->toBe('approved');

    // A file whose applicant is in the need asks for no such paper.
    $other = familyOf($this->region, attributes: ['status' => 'pending_approval']);
    declaresNoTie($director, $other);

    expect(app(CaseService::class)->approve($other, $director)->status)->toBe('approved');
});

it('says on the payment line and in the family’s notice that the caretaker receives on the minors’ behalf', function () {
    $officer = userWithRole('case_officer');
    $treasurer = userWithRole('treasurer');
    $director = userWithRole('executive_director');
    $family = userWithRole('beneficiary');
    $service = app(DisbursementService::class);

    $case = publishedCase($this->region, adults: 1, children: 2, attributes: [
        'applicant_capacity' => 'minors_caretaker', 'counted_in_need' => false, 'user_id' => $family->id,
    ]);
    $plain = publishedCase($this->region, adults: 1, children: 2);

    $line = $service->confirm($case, 2_000, $officer);
    $service->confirm($plain, 2_000, $officer);

    $label = __('sanabel.beneficiary.receives_on_behalf');

    $list = Livewire\Livewire::actingAs($director)->test(ListDisbursements::class)->assertSuccessful()->html();

    expect(substr_count($list, $label))->toBe(1);

    $order = $service->gather([$line], $treasurer);

    Livewire\Livewire::actingAs($director)
        ->test(DisbursementsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => EditDisbursementOrder::class])
        ->assertSee($label);

    $service->submit($order);
    $service->approve($order->refresh(), $director);
    $service->execute($line->refresh(), $treasurer, 'TRF-484', proof: transferProof());

    $notice = AppNotification::where('recipient_id', $family->id)->where('template_key', 'disbursement_to_confirm')->first();

    expect($notice)->not->toBeNull()
        ->and(app(NotificationService::class)->render($notice)['body'])
        ->toContain('نيابة عن القاصرين')
        ->toContain($case->file_number);
});

// ── D. Under eighteen ───────────────────────────────────────────────────

it('refuses a minor as the applicant on the desk and from the field, and says how to file the family', function () {
    $case = familyOf($this->region, adults: 1, children: 1);
    $page = careEditPage($case)
        ->set('data.birth_date', now()->subYears(16)->toDateString())
        ->call('save')
        ->assertHasFormErrors(['birth_date']);

    expect($page->errors()->first('data.birth_date'))->toBe(__('sanabel.cases.minor_applicant'))
        ->and(__('sanabel.cases.minor_applicant'))->toContain('مسؤول عن رعاية قاصرين');

    careSync(['birth_date' => now()->subYears(16)->toDateString()])
        ->assertCreated()
        ->assertJsonPath('accepted', [])
        ->assertJsonPath('refused.0.reason', __('sanabel.cases.minor_applicant'));

    // An adult caretaker of eighteen is filed.
    careSync(['birth_date' => now()->subYears(18)->subDay()->toDateString(), 'applicant_capacity' => 'minors_caretaker'])
        ->assertCreated()
        ->assertJsonPath('refused', []);
});

it('writes no payment line for an applicant under eighteen, and pays the adult caretaker of minors', function () {
    $officer = userWithRole('case_officer');
    $service = app(DisbursementService::class);

    $minor = publishedCase($this->region, adults: 1, children: 2, attributes: ['birth_date' => now()->subYears(17)->toDateString()]);

    expect(fn () => $service->confirm($minor, 10_000, $officer))
        ->toThrow(RuntimeException::class, __('sanabel.disbursement.applicant_under_18'));

    expect(Disbursement::where('beneficiary_id', $minor->id)->count())->toBe(0);

    $caretaker = publishedCase($this->region, adults: 1, children: 2, attributes: [
        'birth_date' => now()->subYears(66)->toDateString(), 'applicant_capacity' => 'minors_caretaker',
    ]);

    expect($service->confirm($caretaker, 10_000, $officer)->status)->toBe('confirmed');
});

// ── E. One person, one live file ────────────────────────────────────────

it('refuses on the desk a member whose number is on another live file, and takes him once that file is closed', function () {
    $uncle = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'approved']);
    $uncle->members()->sole()->forceFill(['national_id_encrypted' => T484_ID])->save();

    $grandmother = familyOf($this->region, adults: 1, children: 1);
    $child = $grandmother->members()->sole();
    $page = careEditPage($grandmother);
    $key = careRowKey($page, $child);

    $page->set("data.members.{$key}.national_id_encrypted", T484_ID)
        ->call('save')
        ->assertHasFormErrors(["members.{$key}.national_id_encrypted"]);

    // The case officer may open the other file, so it is named.
    expect($page->errors()->first("data.members.{$key}.national_id_encrypted"))
        ->toBe(__('sanabel.cases.person_in_file', ['file' => $uncle->file_number]))
        ->and($child->refresh()->national_id_hash)->toBeNull();

    // Nor as the applicant of another file.
    $page = careEditPage($grandmother)->set('data.national_id_encrypted', T484_ID)->call('save');

    expect($page->errors()->first('data.national_id_encrypted'))
        ->toBe(__('sanabel.cases.person_in_file', ['file' => $uncle->file_number]));

    // Moving the child: the uncle's file is closed first.
    $uncle->forceFill(['status' => 'closed'])->save();

    $page = careEditPage($grandmother);
    $page->set("data.members.{$key}.national_id_encrypted", T484_ID)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($child->refresh()->national_id_hash)->toBe(Beneficiary::hashNationalId(T484_ID));
});

it('refuses the same from the field, naming the other file only inside the delegate’s own villages', function () {
    $elsewhere = familyOf($this->region, adults: 1, children: 1, attributes: ['region_id' => placeIn(regionWithRates(), 'village')->id]);
    $elsewhere->members()->sole()->forceFill(['national_id_encrypted' => T484_ID])->save();

    careSync([], [memberRow(['national_id_encrypted' => T484_ID, 'relation' => 'grandson', 'birth_year' => (int) date('Y') - 7])])
        ->assertCreated()
        ->assertJsonPath('accepted', [])
        ->assertJsonPath('refused.0.reason', __('sanabel.cases.person_in_another_file'));

    // An applicant whose number is a member's on that file.
    careSync(['national_id_encrypted' => T484_ID])
        ->assertJsonPath('refused.0.reason', __('sanabel.cases.person_in_another_file'));

    // In the delegate's own village the number is named.
    $mine = familyOf($this->region, adults: 1, children: 1);
    $mine->members()->sole()->forceFill(['national_id_encrypted' => '10987654321'])->save();

    careSync([], [memberRow(['national_id_encrypted' => '10987654321'])], $mine->region)
        ->assertJsonPath('refused.0.reason', __('sanabel.cases.person_in_file', ['file' => $mine->file_number]));

    expect(Beneficiary::withoutGlobalScopes()->where('source', 'field')->count())->toBe(0);

    // Once the other file is closed, the child is filed here.
    $elsewhere->forceFill(['status' => 'closed'])->save();

    careSync([], [memberRow(['national_id_encrypted' => T484_ID, 'relation' => 'grandson', 'birth_year' => (int) date('Y') - 7])])
        ->assertJsonPath('refused', []);

    expect(Beneficiary::withoutGlobalScopes()->where('source', 'field')->count())->toBe(1);
});

it('refuses a change request that writes a number held by another live file', function () {
    $other = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'published']);
    $other->members()->sole()->forceFill(['national_id_encrypted' => T484_ID])->save();

    $case = publishedCase($this->region, adults: 1, children: 1);
    $child = $case->members()->sole();

    $request = app(CaseService::class)->requestChange(
        $case, userWithRole('case_officer'), ['national_id_encrypted' => T484_ID], 'رقم الطفل', $child,
    );

    expect(fn () => app(CaseService::class)->approveChange($request, userWithRole('executive_director')))
        ->toThrow(RuntimeException::class, __('sanabel.cases.person_in_file', ['file' => $other->file_number]));

    expect($child->refresh()->national_id_hash)->toBeNull();
});

it('fills the hash of the numbers already on file once, and a second run changes nothing', function () {
    $case = familyOf($this->region, adults: 1, children: 2);
    [$first, $second] = $case->members()->orderBy('id')->get()->all();

    // Rows as they stood before the column: a number, no hash.
    DB::table('household_members')->where('id', $first->id)->update([
        'national_id_encrypted' => Crypt::encryptString(T484_ID), 'national_id_hash' => null,
    ]);
    // And one already hashed, which the backfill leaves alone.
    DB::table('household_members')->where('id', $second->id)->update([
        'national_id_encrypted' => Crypt::encryptString('10987654321'), 'national_id_hash' => 'kept',
    ]);

    $migration = require database_path('migrations/2026_12_15_230000_minors_in_a_relatives_care.php');

    $migration->up();

    $hashes = fn () => DB::table('household_members')->whereIn('id', [$first->id, $second->id])->orderBy('id')->pluck('national_id_hash')->all();

    expect($hashes())->toBe([Beneficiary::hashNationalId(T484_ID), 'kept']);

    $migration->up();

    expect($hashes())->toBe([Beneficiary::hashNationalId(T484_ID), 'kept']);
});

// ── F. The same rules on every path ─────────────────────────────────────

it('names the other file only to a reader who may open it: an association sees its own files alone', function () {
    // Another body's file in the association's own city.
    $village = placeIn($this->region, 'village');
    $theirs = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'approved', 'region_id' => $village->id]);
    $theirs->members()->sole()->forceFill(['national_id_encrypted' => T484_ID])->save();

    $association = userWithRole('association', ['region_id' => $village->id]);

    expect(app(DuplicateService::class)->heldByAnotherFile(T484_ID, null, $association))
        ->toBe(__('sanabel.cases.person_in_another_file'));

    // Its own file is named to it.
    $own = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'approved', 'region_id' => $village->id, 'created_by' => $association->id]);
    $own->members()->sole()->forceFill(['national_id_encrypted' => '10987654321'])->save();

    expect(app(DuplicateService::class)->heldByAnotherFile('10987654321', null, $association))
        ->toBe(__('sanabel.cases.person_in_file', ['file' => $own->file_number]));
});

it('refuses the order’s approval and the transfer once the applicant turns out to be under eighteen', function () {
    $officer = userWithRole('case_officer');
    $treasurer = userWithRole('treasurer');
    $director = userWithRole('executive_director');
    $service = app(DisbursementService::class);

    $case = publishedCase($this->region, adults: 1, children: 2, attributes: ['birth_date' => now()->subYears(40)->toDateString()]);
    $line = $service->confirm($case, 2_000, $officer);
    $order = $service->gather([$line], $treasurer);
    $service->submit($order);

    $bornOn = fn (int $years) => DB::table('beneficiaries')->where('id', $case->id)
        ->update(['birth_date' => now()->subYears($years)->toDateString()]);

    // The date of birth corrected after the line was written: seventeen.
    $bornOn(17);

    expect(fn () => $service->approve($order->refresh(), $director))
        ->toThrow(RuntimeException::class, __('sanabel.disbursement.order_holds_minor', ['files' => $case->file_number]));

    expect($order->refresh()->status)->toBe('draft')
        ->and($service->mayBeTransferred($line->refresh()))->toBeFalse()
        ->and($case->refresh()->mayReceiveMoney())->toBeFalse();

    // Approved while the date read forty, then corrected before the bank.
    $bornOn(40);
    $service->submit($order->refresh());
    $service->approve($order->refresh(), $director);
    $bornOn(17);

    expect(fn () => $service->execute($line->refresh(), $treasurer, 'TRF-484-B', proof: transferProof()))
        ->toThrow(RuntimeException::class, __('sanabel.disbursement.applicant_under_18'));

    expect($line->refresh()->status)->toBe('approved');
});

it('keeps a synced «يتيم» by the desk’s rule: a married man’s grown son is not one, his grandson marked so is', function () {
    careSync(['gender' => 'male', 'marital_status' => 'married'], [
        memberRow(['relation' => 'son', 'birth_year' => (int) date('Y') - 25, 'is_orphan' => true]),
        memberRow(['relation' => 'grandson', 'birth_year' => (int) date('Y') - 7, 'person_class' => 'child', 'is_orphan' => true]),
    ])->assertCreated()->assertJsonPath('refused', []);

    $members = Beneficiary::withoutGlobalScopes()->where('source', 'field')->sole()->members()->get()->keyBy('relation');

    expect($members['son']->is_orphan)->toBeFalse()
        ->and($members['grandson']->is_orphan)->toBeTrue();
});

it('refuses to approve or reopen a file one of whose people sits on another live file', function () {
    $director = userWithRole('executive_director');
    $cases = app(CaseService::class);

    // The grandmother's file was closed and the boy filed with his uncle.
    $old = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'closed']);
    $old->members()->sole()->forceFill(['national_id_encrypted' => T484_ID])->save();

    $uncle = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'approved']);
    $uncle->members()->sole()->forceFill(['national_id_encrypted' => T484_ID])->save();

    $named = __('sanabel.cases.person_in_file', ['file' => $uncle->file_number]);

    $request = $cases->requestReopen($old, userWithRole('case_officer'), CaseService::reopenReasons()[0]);

    expect(fn () => $cases->approveReopen($request, $director))->toThrow(RuntimeException::class, $named);
    expect($old->refresh()->status)->toBe('closed');

    // Back at the approval desk by another way: approving it is refused too.
    $old->forceFill(['status' => 'pending_approval'])->save();
    declaresNoTie($director, $old);

    expect(fn () => $cases->approve($old->refresh(), $director))->toThrow(RuntimeException::class, $named);
    expect($old->refresh()->status)->toBe('pending_approval');

    // Once the uncle's file lets him go, the old file is approved.
    $uncle->forceFill(['status' => 'closed'])->save();

    expect($cases->approve($old->refresh(), $director)->status)->toBe('approved');
});

it('refuses through the API an applicant who is a member of another live file', function () {
    $other = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'approved']);
    $other->members()->sole()->forceFill(['national_id_encrypted' => T484_ID])->save();

    $delegate = userWithRole('delegate', ['region_id' => $other->region_id]);

    $this->actingAs($delegate, 'sanctum')->postJson('/api/cases', [
        'national_id' => T484_ID,
        'first_name' => 'عدنان',
        'father_name' => 'محمود',
        'family_name' => 'الحوراني',
        'region_id' => $other->region_id,
        'support_type' => 'monthly',
    ])->assertUnprocessable()->assertJsonValidationErrors('national_id');

    expect(Beneficiary::withoutGlobalScopes()->where('national_id_hash', Beneficiary::hashNationalId(T484_ID))->exists())->toBeFalse();
});

it('makes a live file a caretaker’s only with the proof of care on it, on every path', function () {
    $officer = userWithRole('case_officer');
    $director = userWithRole('executive_director');
    $case = publishedCase($this->region, adults: 1, children: 2);

    // Straight on the model.
    expect(fn () => $case->update(['applicant_capacity' => 'minors_caretaker']))
        ->toThrow(RuntimeException::class, __('sanabel.cases.caretaker_proof_before_change'));

    expect($case->refresh()->applicant_capacity)->toBe('in_need');

    // Through a change request, whose approval is the verification.
    $request = app(CaseService::class)->requestChange($case, $officer, ['applicant_capacity' => 'minors_caretaker'], 'الجدة ترعى الأحفاد');

    expect(fn () => app(CaseService::class)->approveChange($request, $director))
        ->toThrow(RuntimeException::class, __('sanabel.cases.caretaker_proof_before_change'));

    // A proof the checks turned away is not a proof.
    $proof = app(MediaService::class)->store(transferProof(), $case, 'guardianship_proof', $officer);
    $proof->forceFill(['scan_status' => Media::REJECTED])->save();

    expect(fn () => app(CaseService::class)->approveChange($request->refresh(), $director))
        ->toThrow(RuntimeException::class, __('sanabel.cases.caretaker_proof_before_change'));

    app(MediaService::class)->store(transferProof(), $case, 'guardianship_proof', $officer);

    app(CaseService::class)->approveChange($request->refresh(), $director);

    expect($case->refresh()->receivesForMinors())->toBeTrue();

    // A file still being built changes freely; the proof is asked at approval.
    $draft = familyOf($this->region, adults: 1, children: 1);
    $draft->update(['applicant_capacity' => 'minors_caretaker']);

    expect($draft->refresh()->receivesForMinors())->toBeTrue();
});

it('says on the desk why a live file cannot become a caretaker’s without the proof', function () {
    $case = familyOf($this->region, adults: 1, children: 2, attributes: ['status' => 'needs_reassessment']);

    $page = careEditPage($case)
        ->set('data.applicant_capacity', 'minors_caretaker')
        ->call('save')
        ->assertHasFormErrors(['applicant_capacity']);

    expect($page->errors()->first('data.applicant_capacity'))->toBe(__('sanabel.cases.caretaker_proof_before_change'))
        ->and($case->refresh()->applicant_capacity)->toBe('in_need');
});

it('does not take a rejected upload as the proof of care at approval', function () {
    $director = userWithRole('executive_director');
    $case = familyOf($this->region, adults: 1, children: 2, attributes: [
        'status' => 'pending_approval', 'applicant_capacity' => 'minors_caretaker',
    ]);
    declaresNoTie($director, $case);

    app(MediaService::class)->store(transferProof(), $case, 'guardianship_proof', userWithRole('case_officer'))
        ->forceFill(['scan_status' => Media::REJECTED])->save();

    expect(fn () => app(CaseService::class)->approve($case->refresh(), $director))
        ->toThrow(RuntimeException::class, __('sanabel.cases.caretaker_proof_missing'));
});

it('refuses from the field a «صفة صاحب الطلب» that is not on the list, by name', function () {
    careSync(['applicant_capacity' => 'guardian'])
        ->assertCreated()
        ->assertJsonPath('accepted', [])
        ->assertJsonPath('refused.0.reason', __('sanabel.field.unknown_applicant_capacity'));

    expect(Beneficiary::withoutGlobalScopes()->where('source', 'field')->count())->toBe(0);
});

it('labels for the donor the orphans the researcher marked, as the count of orphans does', function () {
    $case = publishedCase($this->region, adults: 1, children: 2, attributes: [
        'gender' => 'male', 'marital_status' => 'married', 'case_classifications' => ['orphan'],
    ]);
    [$first, $second] = $case->members()->orderBy('id')->get()->all();
    $first->forceFill(['relation' => 'grandson', 'gender' => 'male', 'is_orphan' => true])->save();
    $second->forceFill(['relation' => 'son', 'gender' => 'male', 'is_orphan' => false])->save();

    $payload = maskedOf($case);
    $labelled = collect($payload['dependents'])->where('is_orphan', true);

    expect($payload['orphans_available'])->toBe(1)
        ->and($labelled)->toHaveCount(1)
        ->and($labelled->first()['orphan_label'])->toBe(__('sanabel.masked.orphan'))
        ->and($labelled->first()['relation_label'])->toBe(__('sanabel.relation.grandson'));
});

it('lists the live files that share a person by file number and count, and nothing personal', function () {
    $a = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'approved']);
    $b = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'published']);
    $closed = familyOf($this->region, adults: 1, children: 1, attributes: ['status' => 'closed']);

    foreach ([$a, $b, $closed] as $file) {
        $file->members()->sole()->forceFill(['national_id_encrypted' => T484_ID, 'name_ar' => 'سامر'])->save();
    }

    Artisan::call('sanabel:shared-members');
    $output = Artisan::output();

    expect($output)
        ->toContain($a->file_number)
        ->toContain($b->file_number)
        ->not->toContain($closed->file_number)
        ->toContain(__('sanabel.shared_members.total', ['count' => 1]))
        ->not->toContain(T484_ID)
        ->not->toContain(Beneficiary::hashNationalId(T484_ID))
        ->not->toContain('سامر');

    // A file in the bin holds nobody, as the save check reads it.
    $b->delete();

    Artisan::call('sanabel:shared-members');

    expect(Artisan::output())->toContain(__('sanabel.shared_members.none'));

    // Once one of them lets him go, nothing is listed.
    $b->restore();
    $b->forceFill(['status' => 'closed'])->save();

    Artisan::call('sanabel:shared-members');

    expect(Artisan::output())->toContain(__('sanabel.shared_members.none'));
});

it('files on the desk the proof handed over with the answer before the row, so a live file becomes a caretaker’s', function () {
    Storage::fake(config('sanabel.media_disk'));
    $case = familyOf($this->region, adults: 1, children: 2, attributes: ['status' => 'needs_reassessment']);

    careEditPage($case)
        ->set('data.applicant_capacity', 'minors_caretaker')
        ->set('data.guardianship_proof', [UploadedFile::fake()->image('proof.jpg')])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($case->refresh()->receivesForMinors())->toBeTrue()
        ->and($case->hasGuardianshipProof())->toBeTrue();
});
