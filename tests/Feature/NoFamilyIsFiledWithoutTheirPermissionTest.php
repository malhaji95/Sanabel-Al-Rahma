<?php

use App\Models\Beneficiary;
use Illuminate\Support\Str;

/*
 | T-352 — a family's permission is not a property of which screen filed them.
 |
 | T-131 put the rule on the desk: no study leaves «مسودة» without both
 | «الاطلاع على سياسة الخصوصية» and «الموافقة عليها». The guard asked which
 | status the file was moving *from*, which works for the desk, where every
 | study begins at `draft`.
 |
 | The field application of T-351 does not begin there. A delegate standing in
 | the house has already verified what they filled in, so the file arrives
 | `verified` and was never a draft at all — `getOriginal('status')` is null,
 | the guard saw no departure from draft, and the two consents were never asked
 | for. A family could be written into the system, at a status the desk treats
 | as checked, having agreed to nothing.
 |
 | This is that hole, named and shut.
 */

beforeEach(function () {
    seedCore();
    $this->area = regionWithRates();
    $this->village = placeIn($this->area, 'village');
    $this->delegate = userWithRole('delegate', ['region_id' => $this->village->id]);
});

function familyWithoutPermission(array $consents = []): array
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
            ], $consents),
            'housing' => ['housing_type' => 'rented'],
        ],
        'rows' => [],
    ];
}

function pushFamily(array $payload)
{
    return test()->actingAs(test()->delegate, 'sanctum')
        ->postJson('/api/field/families/sync', ['families' => [$payload]]);
}

it('refuses a family nobody asked, and writes nothing at all', function () {
    $response = pushFamily(familyWithoutPermission())->assertCreated();

    // Not a 4xx: the push carries a queue, and one family's refusal must not
    // throw away the others. The refusal is per family, by name.
    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(0)
        ->and($response->json('refused.0.reason'))->toBe(__('sanabel.field.consent_required'));
});

it('refuses a family that was asked and declined', function () {
    // `false` is an answer, not a missing box: the family said no. A required
    // field check would let this through, which is why the sync does not use
    // one for consent.
    pushFamily(familyWithoutPermission([
        'privacy_policy_seen' => true,
        'privacy_consent' => false,
    ]))->assertCreated();

    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a consent recorded for a policy nobody was shown', function () {
    pushFamily(familyWithoutPermission([
        'privacy_policy_seen' => false,
        'privacy_consent' => true,
    ]))->assertCreated();

    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(0);
});

it('writes the family that did give its permission', function () {
    pushFamily(familyWithoutPermission([
        'privacy_policy_seen' => true,
        'privacy_consent' => true,
    ]))->assertCreated();

    $family = Beneficiary::withoutGlobalScopes()->sole();

    expect($family->status)->toBe('verified')
        ->and($family->privacy_consent)->toBeTrue()
        ->and($family->privacy_policy_seen)->toBeTrue();
});

it('keeps the file on the device, so the delegate can go back and ask', function () {
    // T-348: a refused family is not a lost visit to a house. The response
    // names the family by the id the device gave it, which is how the queue
    // knows to keep it rather than mark it sent.
    $payload = familyWithoutPermission();

    $response = pushFamily($payload)->assertCreated();

    expect($response->json('refused.0.client_uuid'))->toBe($payload['client_uuid']);
});

/*
 | And the invariant itself, below the sync. The rule belongs in the model: the
 | next screen that files a family must not be able to reopen this.
 */

it('refuses any file created past draft without both consents', function () {
    $this->actingAs($this->delegate);

    $create = fn (array $extra = []) => Beneficiary::create([
        'file_number' => 'F-'.fake()->unique()->numberBetween(1000, 999999),
        'national_id_encrypted' => $id = (string) fake()->unique()->numerify('###########'),
        'national_id_hash' => Beneficiary::hashNationalId($id),
        'first_name' => 'عدنان',
        'father_name' => 'محمود',
        'family_name' => 'الحوراني',
        'region_id' => $this->village->id,
        ...$extra,
    ]);

    expect(fn () => $create(['status' => 'verified']))
        ->toThrow(RuntimeException::class, __('sanabel.beneficiary.privacy_consent_required'));

    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(0);

    // And the desk is untouched: a study still begins as a draft, with the
    // consent step reached in whatever order the visit allows.
    $draft = $create(['status' => 'draft']);

    expect($draft->status)->toBe('draft')
        ->and($draft->privacy_consent)->toBeNull();
});

it('still carries the old system in, where the forms were filled as they were', function () {
    // No signed-in user: the import of «الاطلاع: لا» beside «الموافقة: نعم»
    // keeps the family and the review notice rather than losing the row. The
    // guard above must not have closed that door.
    $family = Beneficiary::create([
        'file_number' => 'F-'.fake()->unique()->numberBetween(1000, 999999),
        'national_id_encrypted' => $id = (string) fake()->unique()->numerify('###########'),
        'national_id_hash' => Beneficiary::hashNationalId($id),
        'first_name' => 'عدنان',
        'father_name' => 'محمود',
        'family_name' => 'الحوراني',
        'region_id' => $this->village->id,
        'status' => 'verified',
    ]);

    expect($family->status)->toBe('verified');
});
