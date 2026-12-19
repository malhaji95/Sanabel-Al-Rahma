<?php

use App\Filament\Resources\BeneficiaryResource\Pages\CreateBeneficiary;
use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Models\Assessment;
use App\Models\Beneficiary;
use App\Models\ChangeRequest;
use App\Models\HouseholdMember;
use App\Services\AssessmentService;
use App\Services\CaseService;
use App\Services\NeedEngine;
use App\Services\ScoreService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

/*
 | T-496 — «ليش ما عم يحسب الزوجة من المعالين وما يحسبها من المبلغ … لازم
 | بمجرد ما يتم اختيار متزوج أو متزوجة يتم احتسابه مباشرة من ضمن المعالين،
 | ويتم حساب مبلغ له», 19 December.
 |
 | The spouse is written on the applicant, not as a member row. While the file
 | says «متزوج» they are a person of the family: priced in the need (the wife
 | class for a man's wife, the adult class for a woman's husband), counted in
 | the family size, the score and the donor's counts, unless their own «معال»
 | is OFF or a member row is that spouse. The fixtures' spouse is OFF (see the
 | factory), so every test here switches them on.
 |
 | The region's rates: adult 5,000, wife 4,000, child 2,000.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
});

/** A married family whose spouse is ON, as every real file starts. */
function marriedFamily(int $adults = 1, int $children = 2, array $attributes = []): Beneficiary
{
    return familyOf(test()->region, $adults, $children, array_merge([
        'marital_status' => 'married',
        'gender' => 'male',
        'spouse_counted_in_need' => true,
    ], $attributes));
}

function spouseSync(array $values)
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
                'gender' => 'male',
                'marital_status' => 'married',
                'spouse_name_ar' => 'زوجة',
                'privacy_policy_seen' => true,
                'privacy_consent' => true,
            ], $values),
            'housing' => ['housing_type' => 'owned'],
        ],
        'rows' => ['household_members' => [
            memberRow(['relation' => 'son', 'birth_year' => (int) date('Y') - 9, 'person_class' => 'child']),
        ]],
    ]]]);
}

it('prices the wife of a married man with no spouse row, and counts her in the household', function () {
    $case = marriedFamily(adults: 1, children: 2);

    $out = app(NeedEngine::class)->compute($case);

    expect($case->householdSize())->toBe(4)
        ->and($case->residentCount())->toBe(4)
        ->and(array_map(fn ($r) => $r['count'], $out['snapshot']['rates']))
        ->toBe(['adult' => 1, 'child' => 2, 'wife' => 1])
        ->and($out['snapshot']['members_total'])->toBe(5000 + 2 * 2000 + 4000);

    // The same file with the spouse's «معال» off is one wife's amount less.
    $case->forceFill(['spouse_counted_in_need' => false])->save();
    $off = app(NeedEngine::class)->compute($case->refresh());

    expect($off['monthly_need'])->toBe($out['monthly_need'] - 4000)
        ->and($case->householdSize())->toBe(3);
});

it('prices the husband of a married woman in the adult class', function () {
    $case = marriedFamily(adults: 1, children: 1, attributes: ['gender' => 'female']);

    $out = app(NeedEngine::class)->compute($case);

    expect($case->householdSize())->toBe(3)
        ->and(array_map(fn ($r) => $r['count'], $out['snapshot']['rates']))
        ->toBe(['adult' => 2, 'child' => 1])
        ->and($out['snapshot']['members_total'])->toBe(2 * 5000 + 2000);
});

it('takes a member row under «زوج/ة» for that spouse and counts them once', function () {
    $case = marriedFamily(adults: 1, children: 2);
    HouseholdMember::factory()->create([
        'beneficiary_id' => $case->id, 'relation' => 'spouse', 'person_class' => 'wife', 'gender' => 'female',
    ]);

    $out = app(NeedEngine::class)->compute($case->refresh());

    expect($case->householdSize())->toBe(4)
        ->and($case->residentCount())->toBe(4)
        ->and($out['snapshot']['rates']['wife']['count'])->toBe(1);

    // The row is the spouse: its own «معال» OFF is not overruled by the file.
    $case->members()->where('relation', 'spouse')->update(['counted_in_need' => false]);
    $off = app(NeedEngine::class)->compute($case->refresh());

    expect($case->householdSize())->toBe(3)
        ->and($off['snapshot']['rates'])->not->toHaveKey('wife');
});

it('takes a spouse switched off out of the need, and still counts what they earn', function () {
    $case = marriedFamily(adults: 1, children: 2);
    $case->forceFill(['spouse_counted_in_need' => false])->save();

    $before = app(NeedEngine::class)->compute($case->refresh());

    expect($before['snapshot']['rates'])->not->toHaveKey('wife')
        ->and($case->householdSize())->toBe(3)
        // Out of the family the support is for, still in its rooms (T-482).
        ->and($case->residentCount())->toBe(4);

    $case->forceFill(['spouse_work_income' => 250000])->save();
    $after = app(NeedEngine::class)->compute($case->refresh());

    expect($after['snapshot']['person_work_income'])->toBe($before['snapshot']['person_work_income'] + 250000)
        ->and($after['monthly_need'])->toBe($before['monthly_need']);
});

it('counts no spouse on a divorced or a widowed file', function (string $status) {
    $case = marriedFamily(adults: 1, children: 2, attributes: ['marital_status' => $status]);

    $out = app(NeedEngine::class)->compute($case);

    expect($case->householdSize())->toBe(3)
        ->and($case->residentCount())->toBe(3)
        ->and($out['snapshot']['rates'])->not->toHaveKey('wife')
        ->and(maskedOf($case)['family_size'])->toBe(3);
})->with(['divorced', 'widowed']);

it('reads the spouse among the people of the score', function () {
    // The applicant, the wife and two children: two dependants of four and
    // two earners, so no single caregiver.
    $case = marriedFamily(adults: 1, children: 2);

    $need = app(NeedEngine::class)->compute($case);
    $score = app(ScoreService::class)->compute($case, $need);
    $w = $score['snapshot']['weights'];

    expect($score['factors']['V'])->toBe(round($w['V_dependents'] * 0.5, 4));
});

it('gives the spouse on the file the age of an elderly applicant, as an elderly spouse row would be', function () {
    // A married man of seventy-six with no income, and his wife: two elders
    // and no earner, so all dependants and an unsupported elder.
    $old = ['birth_date' => now()->subYears(76)->toDateString(), 'dependent' => true];
    $onFile = marriedFamily(adults: 1, children: 0, attributes: $old);

    $withRow = marriedFamily(adults: 1, children: 0, attributes: $old);
    HouseholdMember::factory()->elderly()->create([
        'beneficiary_id' => $withRow->id, 'relation' => 'spouse', 'gender' => 'female',
        'birth_year' => (int) date('Y') - 76,
    ]);
    $withRow->refresh();

    $score = fn (Beneficiary $case) => app(ScoreService::class)
        ->compute($case, app(NeedEngine::class)->compute($case));
    $need = app(NeedEngine::class)->compute($onFile);
    $w = $score($onFile)['snapshot']['weights'];

    expect($onFile->spouseClass())->toBe('elderly')
        ->and(array_map(fn ($r) => $r['count'], $need['snapshot']['rates']))->toBe(['elderly' => 2])
        ->and($need['snapshot']['members_total'])->toBe(2 * 6000)
        ->and($score($onFile)['factors']['V'])->toBe($score($withRow)['factors']['V'])
        ->and($score($onFile)['factors']['V'])->toBe(round($w['V_dependents'] + $w['V_unsupported_elderly'], 4))
        // The donor's bands count the people beside the applicant: the wife.
        ->and(maskedOf($onFile)['age_bands']['elderly'])->toBe(1)
        ->and(maskedOf($onFile)['age_bands']['wife'])->toBe(0);
});

it('tells the donor the family size and the age bands with the spouse in them', function () {
    $case = marriedFamily(adults: 2, children: 2);

    $on = maskedOf($case);

    $case->forceFill(['spouse_counted_in_need' => false])->save();
    $off = maskedOf($case);

    expect($on['family_size'])->toBe(5)
        ->and($off['family_size'])->toBe(4)
        ->and($on['age_bands']['wife'])->toBe($off['age_bands']['wife'] + 1)
        ->and($on['age_bands']['adult'])->toBe($off['age_bands']['adult']);

    $woman = marriedFamily(adults: 1, children: 1, attributes: ['gender' => 'female']);

    expect(maskedOf($woman)['age_bands']['adult'])->toBe(1)
        ->and(maskedOf($woman)['age_bands']['wife'])->toBe(0);
});

it('arrives ON from the field unless the delegate switched it off', function () {
    $field = collect(config('field-form'))->flatten(1)
        ->flatMap(fn ($group) => collect($group['fields'])->map(fn ($f) => [$group['table'], $f]))
        ->first(fn ($pair) => $pair[1]['name'] === 'spouse_counted_in_need');

    expect($field[0])->toBe('beneficiaries')
        ->and($field[1]['default'])->toBeTrue();

    spouseSync([])->assertCreated()->assertJsonPath('refused', []);

    $family = Beneficiary::withoutGlobalScopes()->where('source', 'field')->sole();

    // The applicant, the wife and the son.
    expect($family->spouse_counted_in_need)->toBeTrue()
        ->and($family->householdSize())->toBe(3);

    spouseSync(['spouse_counted_in_need' => false])->assertCreated()->assertJsonPath('refused', []);

    $off = Beneficiary::withoutGlobalScopes()->where('source', 'field')->latest('id')->first();

    expect($off->spouse_counted_in_need)->toBeFalse()
        ->and($off->householdSize())->toBe(2);
});

it('labels the spouse\'s «معال» box on the identity step apart from the applicant\'s', function () {
    $identity = collect(config('field-form')['beneficiary.step_identity'])
        ->firstWhere('table', 'beneficiaries')['fields'];
    $label = fn (string $name) => __(collect($identity)->firstWhere('name', $name)['label']);

    expect($label('spouse_counted_in_need'))->toBe('الزوج أو الزوجة معال')
        ->and($label('spouse_counted_in_need'))->not->toBe($label('counted_in_need'));
});

it('asks «معال» of the spouse on the admin form while married, ON by default', function () {
    $create = Livewire\Livewire::actingAs(userWithRole('case_officer'))->test(CreateBeneficiary::class);

    expect($create->get('data.spouse_counted_in_need'))->toBeTrue();

    // The applicant OFF, holding the file, and nobody else but the wife:
    // she is somebody the support is for.
    $case = marriedFamily(adults: 1, children: 1);
    $page = Livewire\Livewire::actingAs(userWithRole('case_officer'))
        ->test(EditBeneficiary::class, ['record' => $case->getRouteKey()]);

    $page->set('data.counted_in_need', false);

    foreach (array_keys($page->get('data.members')) as $key) {
        $page->set("data.members.{$key}.counted_in_need", false);
    }

    $page->call('save')->assertHasNoFormErrors();

    expect($case->refresh()->householdSize())->toBe(1);

    // And the wife switched off as well leaves nobody.
    $page->set('data.spouse_counted_in_need', false)
        ->call('save')
        ->assertHasFormErrors(['members']);

    expect($case->refresh()->spouse_counted_in_need)->toBeTrue();
});

it('goes through a change request on a live file, and the need is computed again', function () {
    $case = publishedCase($this->region, adults: 1, children: 2, attributes: [
        'marital_status' => 'married', 'gender' => 'male', 'spouse_counted_in_need' => true,
    ]);
    $old = $case->currentAssessment();

    $request = app(CaseService::class)->requestChange(
        $case, userWithRole('case_officer'), ['spouse_counted_in_need' => false], 'هاجر الزوج',
    );

    expect($request->is_material)->toBeTrue()
        ->and(ChangeRequest::fieldsNotChangeable(['spouse_counted_in_need' => false]))->toBe([]);

    app(CaseService::class)->approveChange($request, userWithRole('executive_director'));

    expect($case->refresh()->spouse_counted_in_need)->toBeFalse()
        ->and($case->currentAssessment()->monthly_need)->toBe($old->monthly_need - 4000);
});

it('refuses to approve switching off the spouse when nobody else is counted', function () {
    // The applicant OFF and the members OFF: the wife is the one person the
    // support is for.
    $case = publishedCase($this->region, adults: 1, children: 2, attributes: [
        'marital_status' => 'married', 'gender' => 'male', 'spouse_counted_in_need' => true,
        'counted_in_need' => false,
    ]);
    $case->members()->update(['counted_in_need' => false]);

    expect($case->refresh()->householdSize())->toBe(1);

    $request = app(CaseService::class)->requestChange(
        $case, userWithRole('case_officer'), ['spouse_counted_in_need' => false], 'هاجر الزوج',
    );

    expect(fn () => app(CaseService::class)->approveChange($request, userWithRole('executive_director')))
        ->toThrow(RuntimeException::class, __('sanabel.beneficiary.nobody_in_need'));

    expect($case->refresh()->spouse_counted_in_need)->toBeTrue()
        ->and($request->refresh()->status)->toBe('pending');
});

it('refuses to approve a member made «زوجة» when the spouse on file was the one counted', function () {
    // The applicant OFF and the members OFF: the wife on the file is the one
    // person the support is for, and an uncounted row made «زوجة» takes her
    // place.
    $case = publishedCase($this->region, adults: 2, children: 1, attributes: [
        'marital_status' => 'married', 'gender' => 'male', 'spouse_counted_in_need' => true,
        'counted_in_need' => false,
    ]);
    $case->members()->update(['counted_in_need' => false]);
    $adult = $case->members()->where('person_class', 'adult')->first();

    expect($case->refresh()->householdSize())->toBe(1);

    $request = app(CaseService::class)->requestChange(
        $case, userWithRole('case_officer'), ['relation' => 'spouse'], 'هي الزوجة', $adult,
    );

    expect(fn () => app(CaseService::class)->approveChange($request, userWithRole('executive_director')))
        ->toThrow(RuntimeException::class, __('sanabel.beneficiary.nobody_in_need'));

    expect($adult->refresh()->relation)->not->toBe('spouse')
        ->and($case->refresh()->householdSize())->toBe(1)
        ->and($request->refresh()->status)->toBe('pending');
});

it('takes a change of the applicant\'s gender as material, since it prices the spouse', function () {
    $case = publishedCase($this->region, adults: 1, children: 2, attributes: [
        'marital_status' => 'married', 'gender' => 'male', 'spouse_counted_in_need' => true,
    ]);
    $old = $case->currentAssessment();

    $request = app(CaseService::class)->requestChange(
        $case, userWithRole('case_officer'), ['gender' => 'female'], 'تصحيح الجنس',
    );

    expect($request->is_material)->toBeTrue();

    app(CaseService::class)->approveChange($request, userWithRole('executive_director'));

    // The husband is priced in the adult class now, 5,000 for 4,000.
    expect($case->currentAssessment()->id)->not->toBe($old->id)
        ->and($case->currentAssessment()->monthly_need)->toBe($old->monthly_need + 1000);
});

it('takes a member\'s kinship changed to or from «زوجة» as material', function () {
    $case = publishedCase($this->region, adults: 2, children: 1, attributes: [
        'marital_status' => 'married', 'gender' => 'male', 'spouse_counted_in_need' => true,
    ]);
    $adult = $case->members()->where('person_class', 'adult')->first();
    $officer = userWithRole('case_officer');

    $toSpouse = app(CaseService::class)->requestChange($case, $officer, ['relation' => 'spouse'], 'هي الزوجة', $adult);

    $adult->forceFill(['relation' => 'spouse'])->save();
    $fromSpouse = app(CaseService::class)->requestChange($case, $officer, ['relation' => 'sister'], 'هي الأخت', $adult);

    $child = $case->members()->where('person_class', 'child')->first();
    $neither = app(CaseService::class)->requestChange($case, $officer, ['relation' => 'daughter'], 'ابنة', $child);

    expect($toSpouse->is_material)->toBeTrue()
        ->and($fromSpouse->is_material)->toBeTrue()
        ->and($neither->is_material)->toBeFalse();
});

it('never changes a past assessment, and the next one includes the spouse', function () {
    $case = publishedCase($this->region, adults: 1, children: 2);
    $old = $case->currentAssessment();
    $snapshot = $old->snapshot_json;

    // A file from before: its spouse arrives ON, as the migration leaves them.
    $case->forceFill(['spouse_counted_in_need' => true])->save();

    $new = app(AssessmentService::class)->create($case->refresh(), status: 'approved');
    $stored = Assessment::find($old->id);

    expect($stored->monthly_need)->toBe($old->monthly_need)
        ->and($stored->snapshot_json)->toBe($snapshot)
        ->and($stored->snapshot_json['rates'])->not->toHaveKey('wife')
        ->and($new->snapshot_json['rates']['wife']['count'])->toBe(1)
        ->and($new->monthly_need)->toBe($old->monthly_need + 4000);
});
