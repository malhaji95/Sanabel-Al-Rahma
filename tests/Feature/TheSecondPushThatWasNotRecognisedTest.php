<?php

use App\Models\Beneficiary;
use App\Services\FieldFamilySync;
use Illuminate\Support\Str;

/*
 | T-376 — «Idempotent by design», and it was not.
 |
 | `FieldFamilySync` opens by looking the family up on `client_uuid`, so that
 | a push repeated after a connection that dropped halfway returns the family
 | it already made rather than trying to make a second. The column exists, the
 | service passes it, and the comment says what it is for.
 |
 | The model never named it in `$fillable`, so mass assignment dropped it
 | silently and every family filed from a telephone carried a null. The lookup
 | then matched nothing, the national-number guard answered instead, and the
 | delegate read «this household is already on file F-123» — about the file
 | they themselves had just sent. The device keeps a file it believes was
 | refused, and the seven-day sweep of T-348 eventually deletes work the
 | server already had.
 |
 | Found by a test written for the file number, which is the third time today
 | that mass assignment has refused a field without saying so.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->delegate = userWithRole('delegate', ['region_id' => $this->region->id]);
});

/** A complete family, built from the schema the device itself draws from. */
function aFieldFamilyPayload(array $override = []): array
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
        'file_number' => 'SWA-7701',
    ], $override);

    return ['client_uuid' => (string) Str::uuid(), 'values' => $values, 'rows' => []];
}

it('keeps the key the repeat is recognised by', function () {
    $saved = app(FieldFamilySync::class)->sync($payload = aFieldFamilyPayload(), $this->delegate);

    expect($saved->client_uuid)->toBe($payload['client_uuid']);
});

it('answers a repeated push with the family it already made', function () {
    // The connection dropped after the server wrote the family and before the
    // device heard so. The telephone pushes again, as it is built to.
    $payload = aFieldFamilyPayload();

    $first = app(FieldFamilySync::class)->sync($payload, $this->delegate);
    $again = app(FieldFamilySync::class)->sync($payload, $this->delegate);

    expect($again->getKey())->toBe($first->getKey())
        ->and(Beneficiary::withoutGlobalScopes()->where('file_number', 'SWA-7701')->count())->toBe(1);
});

it('does not answer the delegate with their own earlier push', function () {
    /*
     | What they read before: «هذه الأسرة مسجّلة في الملف SWA-7701», about the
     | file they had sent a second ago — which reads as a refusal and leaves
     | the file sitting on the device.
     */
    $payload = aFieldFamilyPayload();

    app(FieldFamilySync::class)->sync($payload, $this->delegate);

    $second = app(FieldFamilySync::class)->sync($payload, $this->delegate);

    expect($second)->toBeInstanceOf(Beneficiary::class)
        ->and($second->file_number)->toBe('SWA-7701');
});

it('still refuses a genuinely different family with the same household', function () {
    // The guard that was standing in for the broken one is still needed: a
    // second study of the same household, keyed differently, is a duplicate.
    app(FieldFamilySync::class)->sync(aFieldFamilyPayload(), $this->delegate);

    expect(fn () => app(FieldFamilySync::class)->sync(
        aFieldFamilyPayload(['file_number' => 'SWA-7702']),
        $this->delegate,
    ))->toThrow(RuntimeException::class);
});

it('names the key on every family the field files, so the next repeat works too', function () {
    foreach (['SWA-7703', 'SWA-7704'] as $i => $number) {
        $payload = aFieldFamilyPayload([
            'file_number' => $number,
            'national_id_encrypted' => '0987654321'.$i,
        ]);

        expect(app(FieldFamilySync::class)->sync($payload, $this->delegate)->client_uuid)
            ->toBe($payload['client_uuid']);
    }
});
