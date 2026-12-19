<?php

use App\Filament\Resources\BeneficiaryResource\Pages\CreateBeneficiary;
use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Models\Assessment;
use App\Models\Beneficiary;
use App\Models\ChangeRequest;
use App\Models\HealthRecord;
use App\Models\HouseholdMember;
use App\Models\Setting;
use App\Services\AssessmentService;
use App\Services\CaseService;
use App\Services\DependencyRules;
use App\Services\NeedEngine;
use App\Services\ScoreService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

/*
 | T-482 — «بالنسبة للمعال: لأفراد الأسرة نحتاجها تلقائياً معتمدة كمعال،
 | ولصاحب الطلب والزوج/ة تلقائياً معتمدة، وفي حال إطفائها لا يتم احتسابه من
 | ضمن الأسرة من بحاجة دعم», 15 December.
 |
 | «معال» on the screen is `counted_in_need`: ON for everybody unless the
 | researcher switches it off, and OFF takes the person out of the family the
 | support is for. `dependent` is the rules' answer from age and income, and
 | the score's dependants ratio still reads it, among the people who are ON.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
});

function switchOff(HouseholdMember $member): void
{
    $member->forceFill(['counted_in_need' => false])->save();
}

function supportEditPage(Beneficiary $case)
{
    return Livewire\Livewire::actingAs(userWithRole('case_officer'))
        ->test(EditBeneficiary::class, ['record' => $case->getRouteKey()]);
}

function supportSync(array $values, array $members = [])
{
    $village = placeIn(test()->region, 'village');
    $delegate = userWithRole('delegate', ['region_id' => $village->id]);

    return test()->actingAs($delegate, 'sanctum')->postJson('/api/field/families/sync', ['families' => [[
        'client_uuid' => (string) Str::uuid(),
        'reached_step' => 10,
        'values' => [
            'beneficiaries' => array_merge([
                'national_id_encrypted' => (string) fake()->unique()->numerify('###########'),
                'first_name' => 'عدنان',
                'father_name' => 'محمود',
                'family_name' => 'الحوراني',
                'region_id' => $village->id,
                'birth_date' => now()->subYears(40)->toDateString(),
                'privacy_policy_seen' => true,
                'privacy_consent' => true,
            ], $values),
            'housing' => ['housing_type' => 'rented'],
        ],
        'rows' => ['household_members' => $members],
    ]]]);
}

it('starts ON for the applicant and for every new row, the spouse among them, on the admin form', function () {
    $page = Livewire\Livewire::actingAs(userWithRole('case_officer'))->test(CreateBeneficiary::class);

    expect($page->get('data.counted_in_need'))->toBeTrue();

    // A family already on file, and the researcher adds the wife.
    $case = familyOf($this->region, adults: 1, children: 1);
    $edit = supportEditPage($case);
    $before = array_keys($edit->get('data.members'));

    $edit->callFormComponentAction('members', 'add');

    $key = collect(array_keys($edit->get('data.members')))->diff($before)->first();

    expect($key)->not->toBeNull()
        ->and($edit->get("data.members.{$key}.counted_in_need"))->toBeTrue();
});

it('starts ON for the applicant and every member arriving from the field, and keeps an OFF the delegate chose', function () {
    supportSync([], [
        memberRow(['relation' => 'spouse', 'gender' => 'female', 'person_class' => 'wife', 'birth_year' => (int) date('Y') - 36]),
        memberRow(['relation' => 'son', 'birth_year' => (int) date('Y') - 9, 'person_class' => 'child']),
        memberRow(['relation' => 'son', 'birth_year' => (int) date('Y') - 27, 'counted_in_need' => false]),
    ])->assertCreated()->assertJsonPath('refused', []);

    $family = Beneficiary::withoutGlobalScopes()->sole();
    $members = $family->members()->orderBy('id')->get();

    expect($family->counted_in_need)->toBeTrue()
        ->and($members->pluck('counted_in_need')->all())->toBe([true, true, false])
        // `dependent` is the rules' answer, not the box: the child is, the
        // wife of thirty-six is not.
        ->and($members->pluck('dependent')->all())->toBe([false, true, false]);
});

it('says on the field form that «معال» starts ticked', function () {
    $fields = collect(config('field-form'))->flatten(1)
        ->flatMap(fn ($group) => collect($group['fields'])->map(fn ($f) => [$group['table'], $f]))
        ->filter(fn ($pair) => $pair[1]['name'] === 'counted_in_need');

    expect($fields->map(fn ($pair) => $pair[0])->values()->all())->toBe(['beneficiaries', 'household_members'])
        ->and($fields->every(fn ($pair) => $pair[1]['default'] === true))->toBeTrue();
});

it('takes a member switched off out of the need and out of the household size it is priced at', function () {
    // The applicant, three adult rows and three children: seven, band «7+».
    $case = familyOf($this->region, adults: 4, children: 3);
    $case->housing()->update(['housing_type' => 'rent', 'monthly_rent' => 50000]);

    $before = app(NeedEngine::class)->compute($case->refresh());

    // An independent adult son who lives with them.
    switchOff($case->members()->where('person_class', 'adult')->first());

    $after = app(NeedEngine::class)->compute($case->refresh());

    expect($case->householdSize())->toBe(6)
        // T-496 — the residents are the seven and the fixture's wife, whose
        // «معال» is OFF (see the factory) but who lives there.
        ->and($case->residentCount())->toBe(8)
        ->and($before['snapshot']['rates']['adult']['count'])->toBe(4)
        ->and($after['snapshot']['rates']['adult']['count'])->toBe(3)
        ->and($before['snapshot']['rent_reference']['band'])->toBe('7+')
        ->and($after['snapshot']['rent_reference']['band'])->toBe('4-6')
        // One adult reference (5,000) less.
        ->and($after['snapshot']['members_total'])
        ->toBe($before['snapshot']['members_total'] - 5000)
        ->and($after['monthly_need'])->toBeLessThan($before['monthly_need']);
});

it('keeps an applicant switched off on their file and out of its need', function () {
    $case = familyOf($this->region, adults: 1, children: 2);
    $case->forceFill(['counted_in_need' => false])->save();

    $out = app(NeedEngine::class)->compute($case->refresh());

    expect($case->householdSize())->toBe(2)
        ->and(array_map(fn ($r) => $r['count'], $out['snapshot']['rates']))->toBe(['child' => 2])
        ->and($out['monthly_need'])->toBe(2 * 2000);
});

it('derives dependency from the rules, so an adult earner left ON is not a dependant in the ratio', function () {
    // The applicant (38), one adult row and two children.
    $case = familyOf($this->region, adults: 2, children: 2);
    $adult = $case->members()->where('person_class', 'adult')->first();
    $key = collect(supportEditPage($case)->get('data.members'))
        ->search(fn ($row) => (int) ($row['id'] ?? 0) === $adult->id);

    // The researcher leaves «معال» ON and, as the old screen allowed, tries
    // to mark the working son a dependant as well.
    supportEditPage($case)
        ->set("data.members.{$key}.birth_year", (int) date('Y') - 35)
        ->set("data.members.{$key}.occupation", 'employee')
        ->set("data.members.{$key}.counted_in_need", true)
        ->set("data.members.{$key}.dependent", true)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($adult->refresh()->dependent)->toBeFalse()
        ->and($adult->counted_in_need)->toBeTrue();

    $need = app(NeedEngine::class)->compute($case->refresh());
    $score = app(ScoreService::class)->compute($case, $need);
    $w = $score['snapshot']['weights'];

    // Two dependants among four people, and two earners: half the weight.
    expect($score['factors']['V'])->toBe(round($w['V_dependents'] * 0.5, 4));
});

it('still counts everybody in the rooms for overcrowding', function () {
    // Six people in two habitable rooms: three to a room.
    $case = familyOf($this->region, adults: 2, children: 4);
    $case->housing()->update(['habitable_rooms' => 2]);

    $hOf = function () use ($case) {
        $need = app(NeedEngine::class)->compute($case->refresh());

        return app(ScoreService::class)->compute($case, $need)['factors']['H'];
    };

    $before = $hOf();

    $case->members()->where('person_class', 'child')->limit(2)->get()->each(fn ($m) => switchOff($m));

    // Four are ON, which would be two to a room and no overcrowding at all.
    expect($case->refresh()->householdSize())->toBe(4)
        ->and($hOf())->toBe($before);
});

it('refuses a file with nobody ON, on the screen, from the field and by a change request', function () {
    $case = familyOf($this->region, adults: 1, children: 1);
    $page = supportEditPage($case);

    $page->set('data.counted_in_need', false);

    foreach (array_keys($page->get('data.members')) as $key) {
        $page->set("data.members.{$key}.counted_in_need", false);
    }

    $page->call('save')->assertHasFormErrors(['members']);

    expect($case->refresh()->counted_in_need)->toBeTrue()
        ->and($case->members()->where('counted_in_need', false)->count())->toBe(0);

    // From the field: the applicant switched off and no member to count.
    supportSync(['counted_in_need' => false])
        ->assertCreated()
        ->assertJsonPath('accepted', [])
        ->assertJsonPath('refused.0.reason', __('sanabel.beneficiary.nobody_in_need'));

    expect(Beneficiary::withoutGlobalScopes()->where('source', 'field')->count())->toBe(0);

    // A change request taking off the last person ON.
    $live = publishedCase($this->region, adults: 1, children: 1);
    $live->forceFill(['counted_in_need' => false])->save();
    $child = $live->members()->sole();

    $request = app(CaseService::class)->requestChange(
        $live, userWithRole('case_officer'), ['counted_in_need' => false], 'ابن مستقل', $child,
    );

    expect(fn () => app(CaseService::class)->approveChange($request, userWithRole('executive_director')))
        ->toThrow(RuntimeException::class, __('sanabel.beneficiary.nobody_in_need'));

    expect($child->refresh()->counted_in_need)->toBeTrue()
        ->and($request->refresh()->status)->toBe('pending');
});

it('goes through a change request on a live file, and the need is computed again', function () {
    $case = publishedCase($this->region, adults: 3, children: 1);
    $son = $case->members()->where('person_class', 'adult')->first();
    $old = $case->currentAssessment();

    $request = app(CaseService::class)->requestChange(
        $case, userWithRole('case_officer'), ['counted_in_need' => false], 'ابن مستقل بنفسه', $son,
    );

    expect($request->is_material)->toBeTrue()
        ->and(ChangeRequest::fieldsNotChangeable(['counted_in_need' => false]))->toBe([]);

    app(CaseService::class)->approveChange($request, userWithRole('executive_director'));

    expect($son->refresh()->counted_in_need)->toBeFalse()
        ->and($case->refresh()->currentAssessment()->monthly_need)->toBe($old->monthly_need - 5000);
});

it('tells the donor the size and the dependants of the family the support is for', function () {
    $case = familyOf($this->region, adults: 2, children: 3);

    $before = maskedOf($case);

    switchOff($case->members()->where('person_class', 'child')->first());
    switchOff($case->members()->where('person_class', 'adult')->first());

    $after = maskedOf($case);

    expect($after['family_size'])->toBe($before['family_size'] - 2)
        ->and($after['age_bands']['child'])->toBe($before['age_bands']['child'] - 1)
        ->and($after['age_bands']['adult'])->toBe($before['age_bands']['adult'] - 1)
        ->and($after['dependents_count'])->toBe($before['dependents_count'] - 1)
        ->and(count($after['dependents']))->toBe(count($before['dependents']) - 1);
});

it('never changes a past assessment, and the next one follows the new rule', function () {
    $case = publishedCase($this->region, adults: 2, children: 3);
    $old = $case->currentAssessment();
    $snapshot = $old->snapshot_json;

    switchOff($case->members()->where('person_class', 'child')->first());

    $new = app(AssessmentService::class)->create($case->refresh(), status: 'approved');
    $stored = Assessment::find($old->id);

    expect($stored->monthly_need)->toBe($old->monthly_need)
        ->and($stored->snapshot_json)->toBe($snapshot)
        ->and($stored->snapshot_json['rates']['child']['count'])->toBe(3)
        ->and($new->snapshot_json['rates']['child']['count'])->toBe(2)
        ->and($new->monthly_need)->toBe($old->monthly_need - 2000);
});

it('does not take a blank member row the field form added, «معال» ticked by itself, for a half-written one', function () {
    // The row exactly as the form's «add» builds it: every box at its default.
    $fields = collect(config('field-form'))->flatten(1)
        ->firstWhere('table', 'household_members')['fields'];
    $blank = collect($fields)->mapWithKeys(fn ($f) => [$f['name'] => $f['default'] ?? ''])->all();

    expect($blank['counted_in_need'])->toBeTrue();

    supportSync([], [$blank])
        ->assertCreated()
        ->assertJsonPath('refused', [])
        ->assertJsonPath('accepted.0.incomplete_rows', []);

    $family = Beneficiary::withoutGlobalScopes()->sole();

    expect($family->status)->toBe('verified')
        ->and($family->members()->count())->toBe(0);
});

/*
 | T-492 — «الدخل بمجرد ادخاله ينحسب من ضمن دخل الاسرة», 16 December, and in
 | their voice note: «يعني أي دخل بيتم إدخاله بينحسب، ولكن كمعال ما بينحسب
 | الشخص». A person switched OFF is out of the need, and what they earn is
 | still the family's income. This replaces T-482's exclusion.
 */
it('counts in the household income what a person switched off earns, the applicant too', function () {
    $case = familyOf($this->region, adults: 3, children: 2);
    $son = $case->members()->where('person_class', 'adult')->first();
    switchOff($son);

    $compute = fn () => app(NeedEngine::class)->compute($case->refresh());
    $before = $compute();

    expect($before['gap'])->toBeGreaterThan(0);

    // A son switched off, whose wage is written on him.
    $son->forceFill(['work_income' => 1000000])->save();
    $after = $compute();

    expect($after['snapshot']['person_work_income'])->toBe($before['snapshot']['person_work_income'] + 1000000)
        // He is still out of the need: only the income moved.
        ->and($after['monthly_need'])->toBe($before['monthly_need'])
        ->and($after['gap'])->toBe(0);

    // The applicant only holding the file for the children.
    $son->forceFill(['work_income' => 0])->save();
    $case->forceFill(['counted_in_need' => false])->save();
    $offApplicant = $compute();
    $case->forceFill(['work_income' => 1000000])->save();

    expect($compute()['snapshot']['person_work_income'])->toBe($offApplicant['snapshot']['person_work_income'] + 1000000)
        ->and($compute()['monthly_need'])->toBe($offApplicant['monthly_need'])
        ->and($compute()['gap'])->toBe(0);
});

/*
 | T-492 — «الدخل بمجرد ادخاله ينحسب من ضمن دخل الاسرة», 16 December: what a
 | person switched OFF earns still provides for the family, so the donor's
 | «يوجد معيل» counts them as it did before T-482.
 */
it('tells the donor of a breadwinner whatever the earner\'s «معال» says', function () {
    Setting::put('show_household_profile', true);

    $case = familyOf($this->region, adults: 2, children: 2, attributes: ['work_status' => 'no']);
    $son = $case->members()->where('person_class', 'adult')->sole();
    $son->forceFill(['birth_year' => (int) date('Y') - 30, 'occupation' => 'employee'])->save();

    expect(maskedOf($case)['has_breadwinner'])->toBeTrue();

    // The son is switched off, and his wage is still the family's.
    switchOff($son);

    expect(maskedOf($case)['has_breadwinner'])->toBeTrue();

    // The son stops working; the applicant works, switched off, holding
    // the file for the children.
    $son->forceFill(['occupation' => 'jobseeker'])->save();

    expect(maskedOf($case)['has_breadwinner'])->toBeFalse();

    $case->forceFill(['work_status' => 'yes', 'counted_in_need' => false])->save();

    expect(maskedOf($case)['has_breadwinner'])->toBeTrue();
});

it('leaves out of the score the health records of a member switched off, and of an applicant switched off', function () {
    $mOf = function (Beneficiary $case) {
        $need = app(NeedEngine::class)->compute($case->refresh());

        return app(ScoreService::class)->compute($case, $need)['factors']['M'];
    };

    // A member's illness.
    $case = familyOf($this->region, adults: 2, children: 2);
    $son = $case->members()->where('person_class', 'adult')->sole();
    HealthRecord::factory()->create(['beneficiary_id' => $case->id, 'member_id' => $son->id, 'severity_band' => 75]);

    expect($mOf($case))->toBeGreaterThan(0.0);

    switchOff($son);

    expect($mOf($case))->toBe(0.0);

    // The applicant's own, written on no member.
    $other = familyOf($this->region, adults: 1, children: 2);
    HealthRecord::factory()->create(['beneficiary_id' => $other->id, 'member_id' => null, 'severity_band' => 75]);

    expect($mOf($other))->toBeGreaterThan(0.0);

    $other->forceFill(['counted_in_need' => false])->save();

    expect($mOf($other))->toBe(0.0);
});

it('takes dependency off the change request, and writes it again from what the approved change moves', function () {
    $case = publishedCase($this->region, adults: 2, children: 1);
    $officer = userWithRole('case_officer');
    $director = userWithRole('executive_director');

    expect(ChangeRequest::fieldsNotChangeable(['dependent' => true]))->toBe(['dependent'])
        ->and(fn () => app(CaseService::class)->requestChange($case, $officer, ['dependent' => true], 'معال'))
        ->toThrow(RuntimeException::class);

    // The child's year of birth was wrong: he is twenty-eight.
    $child = $case->members()->where('person_class', 'child')->sole();
    $assessments = $case->assessments()->count();

    $request = app(CaseService::class)->requestChange(
        $case, $officer, ['birth_year' => (int) date('Y') - 28], 'سنة الميلاد', $child,
    );
    app(CaseService::class)->approveChange($request, $director);

    expect($child->refresh()->dependent)->toBeFalse()
        // The score reads `dependent`, so the study is computed again.
        ->and($case->assessments()->count())->toBe($assessments + 1);

    // The applicant is seventy and does not work: a dependant, until the
    // wage he was found to earn is written.
    $request = app(CaseService::class)->requestChange(
        $case, $officer, ['birth_date' => now()->subYears(70)->toDateString(), 'work_income' => 0], 'العمر',
    );
    app(CaseService::class)->approveChange($request, $director);

    expect($case->refresh()->dependent)->toBeTrue();

    $request = app(CaseService::class)->requestChange($case, $officer, ['work_income' => 300000], 'الدخل');
    app(CaseService::class)->approveChange($request, $director);

    expect($case->refresh()->dependent)->toBeFalse();
});

it('tells the donor the family size the need is computed for, the applicant in it while ON and never twice', function () {
    // The applicant, one adult row and two children.
    $case = familyOf($this->region, adults: 2, children: 2);

    expect(maskedOf($case)['family_size'])->toBe(4)
        ->and(maskedOf($case)['family_size'])->toBe($case->householdSize());

    // The applicant written again as a «رب الأسرة» row is not a fifth.
    HouseholdMember::factory()->adult()->create(['beneficiary_id' => $case->id, 'relation' => 'head']);

    expect(maskedOf($case)['family_size'])->toBe(4);

    $case->forceFill(['counted_in_need' => false])->save();

    expect(maskedOf($case)['family_size'])->toBe(3);
});

/*
 | T-492 — «الدخل بمجرد ادخاله ينحسب من ضمن دخل الاسرة», 16 December: the
 | spouse's income, once written, is the family's even with the spouse
 | switched off.
 */
it('counts the spouse income with a spouse switched off', function () {
    $case = familyOf($this->region, adults: 2, children: 2);
    $spouse = $case->members()->where('person_class', 'adult')->first();
    $spouse->forceFill(['relation' => DependencyRules::SPOUSE])->save();
    $case->forceFill(['spouse_work_income' => 1000000])->save();

    $income = fn () => app(NeedEngine::class)->personWorkIncome($case->refresh());
    $on = $income();

    expect($on)->toBeGreaterThanOrEqual(1000000);

    switchOff($spouse);

    expect($income())->toBe($on);
});
