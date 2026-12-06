<?php

use App\Models\Beneficiary;

/*
 | T-378 — a number the register does not already hold.
 |
 | Found on the live register on 6 December. `nextFileNumber()` answered
 | `max(id) + 1`, which is the same as the highest file number only while
 | every file was numbered by this method in the order it was created. They
 | are not: the number is a box anybody may type.
 |
 | Fifty-seven files, ids reaching 57, and the highest number actually held
 | was SWA-0060. So the form offered SWA-0058 — and two files later it would
 | have offered SWA-0060, which exists. The clerk would have been refused by
 | the unique index, with a validation message about a field they had not
 | touched and could not explain.
 |
 | The register also holds `SWA -0005`, `SR0000096`, `SR0000038` and `2`, all
 | typed by hand and all real. A generator that trips over them is a generator
 | that stops working the first time somebody types in a hurry.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
});

/** A file at exactly this number, however odd the number is. */
function fileNumbered(string $number): Beneficiary
{
    $case = publishedCase(test()->region);
    $case->forceFill(['file_number' => $number])->save();

    return $case->refresh();
}

it('offers a number nobody holds', function () {
    fileNumbered('SWA-0060');

    expect(Beneficiary::nextFileNumber())->toBe('SWA-0061');
});

it('reads the highest number held, not the highest row id', function () {
    // The shape of the live register: few rows, a number far above them.
    fileNumbered('SWA-0060');

    $proposed = Beneficiary::nextFileNumber();

    expect(Beneficiary::withoutGlobalScopes()->where('file_number', $proposed)->exists())
        ->toBeFalse("«{$proposed}» is already held");
});

it('steps past a number a hand already wrote above it', function () {
    fileNumbered('SWA-0060');
    fileNumbered('SWA-0061');

    expect(Beneficiary::nextFileNumber())->toBe('SWA-0062');
});

it('is not stopped by the numbers the register actually holds', function () {
    // Every one of these is on the live register.
    foreach (['SWA -0005', 'SR0000096', 'SR0000038', '2'] as $odd) {
        fileNumbered($odd);
    }

    fileNumbered('SWA-0060');

    expect(Beneficiary::nextFileNumber())->toBe('SWA-0061');
});

it('reads the digits out of a number written with a stray space', function () {
    // `SWA -0005` is a file numbered five, however it was typed, and the next
    // number must not land on top of it.
    fileNumbered('SWA -0009');

    expect(Beneficiary::nextFileNumber())->toBe('SWA-0010');
});

it('counts a file somebody deleted, because its number is still taken', function () {
    /*
     | Rule 3 — nothing is hard-deleted, and the unique index does not care
     | whether a row is trashed. A number freed by deletion is not free.
     */
    $case = fileNumbered('SWA-0060');
    $case->delete();

    expect(Beneficiary::nextFileNumber())->toBe('SWA-0061');
});

it('starts at the first number on an empty register', function () {
    Beneficiary::withoutGlobalScopes()->forceDelete();

    expect(Beneficiary::nextFileNumber())->toBe('SWA-0001');
});

it('grows past four digits rather than colliding at ten thousand', function () {
    fileNumbered('SWA-9999');

    expect(Beneficiary::nextFileNumber())->toBe('SWA-10000');
});
