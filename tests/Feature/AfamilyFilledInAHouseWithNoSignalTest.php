<?php

use App\Models\Beneficiary;
use App\Models\Region;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 | T-351 — the family a delegate filled in with no signal, arriving.
 |
 | The payload comes from a telephone that may have been lost, rooted or simply
 | tampered with, and it names columns. So most of what is asserted here is
 | what the server refuses, not what it writes.
 */

beforeEach(function () {
    seedCore();
    $this->area = regionWithRates();
    $this->village = placeIn($this->area, 'village');
    $this->delegate = userWithRole('delegate', ['region_id' => $this->village->id]);
});

function familyPayload(array $overrides = [], array $rows = []): array
{
    return [
        'client_uuid' => (string) Str::uuid(),
        'reached_step' => 10,
        'values' => [
            'beneficiaries' => array_merge([
                'file_number' => 'F-'.fake()->unique()->numberBetween(1000, 999999),
                'national_id_encrypted' => (string) fake()->unique()->numerify('###########'),
                'first_name' => 'عدنان',
                'father_name' => 'محمود',
                'family_name' => 'الحوراني',
                'region_id' => test()->village->id,

                // T-352 — no family is filed without their own permission, so
                // every payload below carries what the delegate asked in the
                // house. The test that leaves them out is in
                // NoFamilyIsFiledWithoutTheirPermissionTest.
                'privacy_policy_seen' => true,
                'privacy_consent' => true,
            ], $overrides),

            // `housing.housing_type` is the one field outside the family's own
            // row that the database insists on.
            'housing' => ['housing_type' => 'rented'],
        ],
        'rows' => $rows,
    ];
}

function push(array $payload): TestResponse
{
    return test()->actingAs(test()->delegate, 'sanctum')
        ->postJson('/api/field/families/sync', ['families' => [$payload]]);
}

it('writes the family the delegate filled in', function () {
    $response = push(familyPayload())->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    expect($family->first_name)->toBe('عدنان')
        ->and($family->source)->toBe('field')
        ->and($family->created_by)->toBe($this->delegate->id)
        ->and($family->national_id_hash)->not->toBeEmpty()
        ->and($response->json('accepted.0.file_number'))->toBe($family->file_number);
});

it('arrives verified in the field, waiting for the area supervisor', function () {
    push(familyPayload())->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    /*
     | The delegate was standing in the house, so the field verification is
     | done and the file waits for the supervisor — the association's decision
     | of 3 December. And `field_verified_by` keeps the separation of duties:
     | the hand that verified cannot be the hand that endorses.
     */
    expect($family->status)->toBe('verified')
        ->and($family->field_verified_by)->toBe($this->delegate->id)
        ->and($family->field_verified_at)->not->toBeNull();
});

it('names the box the delegate left empty, rather than failing on a column', function () {
    $response = push(familyPayload(['father_name' => '']))->assertCreated();

    /*
     | Every field the schema calls required is a column the database refuses
     | empty — one was derived from the other — so a family missing one cannot
     | be written at all. The device keeps the file (T-348) and the delegate is
     | told which box to go back to; the alternative is a NOT NULL violation,
     | which says the same thing in a language nobody in a village reads.
     */
    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(0)
        ->and($response->json('refused.0.reason'))->toContain(__('sanabel.beneficiary.father_name'));
});

it('refuses to write a column that is on no screen', function () {
    /*
     | The whole security of this endpoint. `status`, `approved_by` and
     | `endorsed_at` are not fields a delegate fills in, so they are not in the
     | schema, so they cannot arrive from a device — whatever the device sends.
     */
    $other = userWithRole('case_officer');

    push(familyPayload([
        'status' => 'published',
        'approved_by' => $other->id,
        'approved_at' => now()->toDateTimeString(),
        'endorsed_by' => $other->id,
        'duplicate_review_flag' => false,
    ]))->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    expect($family->status)->toBe('verified')
        ->and($family->approved_by)->toBeNull()
        ->and($family->approved_at)->toBeNull()
        ->and($family->endorsed_by)->toBeNull();
});

it('files the family inside the delegate’s own subtree, whatever the payload names', function () {
    $elsewhere = Region::create([
        'parent_id' => $this->area->id, 'type' => 'village',
        'name_ar' => 'قرية بعيدة', 'is_active' => true,
    ]);

    push(familyPayload(['region_id' => $elsewhere->id]))->assertCreated();

    // «المناديب يقدر يطلع على بيانات قريته فقط», 13 October.
    expect(Beneficiary::withoutGlobalScopes()->sole()->region_id)->toBe($this->village->id);
});

it('writes the repeating lists the delegate added', function () {
    push(familyPayload([], [
        'household_members' => [
            ['name_ar' => 'سارة', 'relation' => 'daughter', 'birth_year' => 2015,
                'gender' => 'female', 'person_class' => 'child'],
            ['name_ar' => 'خالد', 'relation' => 'son', 'birth_year' => 2012,
                'gender' => 'male', 'person_class' => 'child'],
            // A row added and left empty is not a household member.
            ['name_ar' => '', 'relation' => ''],
        ],
    ]))->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    expect($family->members()->count())->toBe(2)
        ->and($family->members()->pluck('name_ar')->all())->toBe(['سارة', 'خالد']);
});

it('makes one family out of a push repeated after a flaky connection', function () {
    $payload = familyPayload();

    push($payload)->assertCreated();
    push($payload)->assertCreated();

    // The device keeps the file until the server confirms it, so a retry is
    // the normal case and not an error.
    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(1);
});

it('computes no score, because the tables it reads are not on the telephone', function () {
    push(familyPayload())->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    // A figure worked out on a device that has no reference values is a figure
    // worked out from nothing.
    expect($family->assessments()->count())->toBe(0)
        ->and($family->last_assessment_at)->toBeNull();
});

it('tells the second delegate the household already holds a file', function () {
    $nationalId = (string) fake()->numerify('###########');

    push(familyPayload(['national_id_encrypted' => $nationalId]))->assertCreated();
    $first = Beneficiary::withoutGlobalScopes()->sole();

    $second = push(familyPayload(['national_id_encrypted' => $nationalId]))->assertCreated();

    /*
     | T-16 put a unique index on the national number: a household holds one
     | file and no more, and that index is what stops the same family being
     | supported twice. So the second cannot be written — and is refused by
     | name rather than silently, which is more use to a delegate standing in a
     | doorway than a flag they would never see.
     */
    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(1)
        ->and($second->json('accepted'))->toBe([])
        ->and($second->json('refused.0.reason'))->toContain($first->file_number);
});

it('keeps the family when one row of a list cannot be written', function () {
    $response = push(familyPayload([], [
        'household_members' => [
            ['name_ar' => 'سارة', 'relation' => 'daughter', 'birth_year' => 2015,
                'gender' => 'female', 'person_class' => 'child'],
            // No year of birth: the database will not take it.
            ['name_ar' => 'خالد', 'relation' => 'son'],
        ],
    ]))->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    /*
     | Letting the row fail the transaction would lose the whole family, and
     | with it the visit to the house: a delegate would push a day's work and
     | be told nothing arrived.
     */
    expect($family->members()->count())->toBe(1)
        ->and($family->status)->toBe('draft')
        ->and($response->json('accepted.0.incomplete_rows.0'))->toContain('birth_year');
});

it('lets one bad family through without taking the day’s work with it', function () {
    $good = familyPayload();
    $bad = familyPayload(['file_number' => null, 'first_name' => null]);

    $response = $this->actingAs($this->delegate, 'sanctum')
        ->postJson('/api/field/families/sync', ['families' => [$bad, $good]])
        ->assertCreated();

    expect($response->json('accepted'))->toHaveCount(1)
        ->and($response->json('refused'))->toHaveCount(1)
        ->and($response->json('refused.0.client_uuid'))->toBe($bad['client_uuid']);
});

it('opens to nobody who does not work in the field', function () {
    $this->actingAs(userWithRole('treasurer'), 'sanctum')
        ->postJson('/api/field/families/sync', ['families' => [familyPayload()]])
        ->assertForbidden();
});

it('gives the family its file number, and never asks the delegate for one', function () {
    /*
     | T-403 — «رقم الملف لازم يتم توليده تلقائيا», ١١ ديسمبر.
     |
     | وكانَ صندوقاً إلزامياً يُكتَبُ في بيتٍ بلا شبكةٍ ولا طريقَ لسؤالِ ما
     | الرقمُ التالي, ومن هنا جاءَ عطبُ T-375: قريتانِ تختارانِ الرقمَ نفسَه,
     | والثانيةُ تُرَدُّ بعدَ أن أُنجِزَ العمل.
     */
    $payload = familyPayload();
    unset($payload['values']['beneficiaries']['file_number']);

    $response = push($payload)->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    expect($family->file_number)->toStartWith('SWA-')
        ->and($response->json('accepted.0.file_number'))->toBe($family->file_number);
});

it('gives two families filled in the same hour two different numbers', function () {
    $first = familyPayload();
    $second = familyPayload();
    unset($first['values']['beneficiaries']['file_number'], $second['values']['beneficiaries']['file_number']);

    push($first)->assertCreated();
    push($second)->assertCreated();

    expect(Beneficiary::withoutGlobalScopes()->pluck('file_number')->unique())->toHaveCount(2);
});

it('no longer puts a box for the number on the form at all', function () {
    $fields = collect(test()->actingAs(test()->delegate, 'sanctum')->getJson('/api/field/form')->json('steps'))
        ->pluck('groups')->flatten(1)->pluck('fields')->flatten(1)->pluck('name');

    expect($fields)->not->toContain('file_number');
});
