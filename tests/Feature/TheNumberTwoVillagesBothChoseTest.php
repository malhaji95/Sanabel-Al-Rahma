<?php

use App\Models\Beneficiary;
use App\Services\FieldFamilySync;
use Illuminate\Support\Str;

/*
 | T-375 — the file number two villages both chose, and what the delegate was
 | told about it.
 |
 | Asked plainly on 6 December: can a delegate edit the file number? They can.
 | It is a required box on the field form, typed in a house with no signal and
 | no way to ask what the next number is — the device is sent the form, never
 | a suggested number.
 |
 | So two delegates can choose the same one, and the unique index that stops a
 | number meaning two families refuses the second. It refused it in Postgres's
 | own words: nine hundred and forty-seven characters of English SQL, carrying
 | the whole INSERT with the family's answers and the hash of their national
 | number, delivered to a telephone in a village by a controller that caught
 | every throwable alike and handed back its message.
 |
 | Measured before it was fixed, not guessed.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->delegate = userWithRole('delegate', ['region_id' => $this->region->id]);
    $this->taken = publishedCase($this->region);
});

/** A complete family, built from the schema the device itself draws from. */
function aFamilyFromTheField(array $override = []): array
{
    $values = [];

    foreach (config('field-form') as $groups) {
        foreach ($groups as $group) {
            if ($group['repeats'] ?? false) {
                continue;
            }

            foreach ($group['fields'] as $f) {
                if (! ($f['required'] ?? false)) {
                    continue;
                }

                $values[$group['table']][$f['name']] = match ($f['type'] ?? 'text') {
                    'number' => 1,
                    'date' => '1990-01-01',
                    'boolean', 'checkbox' => true,
                    'select' => $f['options'][0]['value'] ?? ($f['options'][0] ?? 'other'),
                    default => 'قيمة',
                };
            }
        }
    }

    $values['beneficiaries'] = array_merge($values['beneficiaries'], [
        'region_id' => test()->delegate->region_id,
        'national_id_encrypted' => '09876543210',
        'birth_date' => '1990-01-01',
        'privacy_policy_seen' => true,
        'privacy_consent' => true,
    ], $override);

    return ['client_uuid' => (string) Str::uuid(), 'values' => $values, 'rows' => []];
}

it('refuses a number another family already holds, and names it', function () {
    $payload = aFamilyFromTheField(['file_number' => $this->taken->file_number]);

    expect(fn () => app(FieldFamilySync::class)->sync($payload, $this->delegate))
        ->toThrow(RuntimeException::class, __('sanabel.field.file_number_taken', [
            'file' => $this->taken->file_number,
        ]));
});

it('never hands a delegate the database’s own words', function () {
    /*
     | The whole point. What was shown before carried the INSERT statement,
     | every typed answer, and the HMAC of the household's national number.
     */
    try {
        app(FieldFamilySync::class)->sync(
            aFamilyFromTheField(['file_number' => $this->taken->file_number]),
            $this->delegate,
        );

        $message = '';
    } catch (\Throwable $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toContain('SQLSTATE')
        ->and($message)->not->toContain('insert into')
        ->and($message)->not->toContain('unique constraint')
        ->and(mb_strlen($message))->toBeLessThan(200);
});

it('writes the number the delegate chose when nobody holds it', function () {
    // The box is theirs to fill: the association numbers its own paper files
    // and the delegate is standing in front of one.
    $saved = app(FieldFamilySync::class)->sync(
        aFamilyFromTheField(['file_number' => 'SWA-9901']),
        $this->delegate,
    );

    expect($saved->file_number)->toBe('SWA-9901');
});

it('still refuses a household that already holds a file, by its file number', function () {
    // T-351's own refusal, unchanged: the national number is checked before
    // the file number, because «this family is already on file F-123» is the
    // more useful sentence of the two.
    $payload = aFamilyFromTheField([
        'file_number' => 'SWA-9903',
        'national_id_encrypted' => $this->taken->national_id_encrypted,
    ]);

    expect(fn () => app(FieldFamilySync::class)->sync($payload, $this->delegate))
        ->toThrow(RuntimeException::class, __('sanabel.field.already_filed', [
            'file' => $this->taken->file_number,
        ]));
});

/*
 | And the guard itself, at the door the device actually knocks on.
 |
 | Everything above drives the service, where every refusal is a sentence
 | somebody wrote. The controller's job is the other half: whatever the
 | database refuses on its own, for a reason nobody anticipated, must still
 | not travel to a telephone as SQL. `legacy_file_no` is the honest way to
 | provoke it — optional on the field form, unique in the database, and
 | checked nowhere before the insert.
 */

it('lets no database refusal reach the device, whatever caused it', function () {
    $first = aFamilyFromTheField([
        'file_number' => 'SWA-8801',
        'legacy_file_no' => 'OLD-777',
    ]);

    $second = aFamilyFromTheField([
        'file_number' => 'SWA-8802',
        'legacy_file_no' => 'OLD-777',          // the same old paper file
        'national_id_encrypted' => '09811111111',
    ]);

    $response = $this->actingAs($this->delegate, 'sanctum')
        ->postJson('/api/field/families/sync', ['families' => [$first, $second]])
        ->assertCreated();

    expect($response->json('accepted'))->toHaveCount(1)
        ->and($response->json('refused'))->toHaveCount(1);

    $reason = $response->json('refused.0.reason');

    expect($reason)->toBe(__('sanabel.field.refused_by_the_record'))
        ->and($reason)->not->toContain('SQLSTATE')
        ->and($reason)->not->toContain('insert into');

    // And nothing anywhere else in the answer carries the statement either.
    expect($response->getContent())->not->toContain('SQLSTATE')
        ->and($response->getContent())->not->toContain('insert into')
        ->and($response->getContent())->not->toContain('unique constraint');
});

it('does not let one refused family take the day’s other files down', function () {
    // T-351's own promise, held at the same door: the first family is written
    // and answered for even though the second cannot be.
    $first = aFamilyFromTheField(['file_number' => 'SWA-8803', 'legacy_file_no' => 'OLD-888']);
    $second = aFamilyFromTheField([
        'file_number' => 'SWA-8804',
        'legacy_file_no' => 'OLD-888',
        'national_id_encrypted' => '09822222222',
    ]);

    $response = $this->actingAs($this->delegate, 'sanctum')
        ->postJson('/api/field/families/sync', ['families' => [$first, $second]])
        ->assertCreated();

    expect($response->json('accepted.0.file_number'))->toBe('SWA-8803');
});
