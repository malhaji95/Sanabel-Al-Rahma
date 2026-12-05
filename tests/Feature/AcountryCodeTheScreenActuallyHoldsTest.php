<?php

use App\Services\IdentityFormat;
use Illuminate\Support\Facades\Validator;

/*
 | T-368 — «المفروض رمز الدولة الموجود معتمد, ولكنه يعتبره أنه مثال», 5 December.
 |
 | The field refused «مفتاح الدولة غير معروف» about a code the screen had just
 | shown. Both halves were true: the number held no country code, and the
 | button beside it was showing «+963» — not as a choice anybody had made, but
 | as a fixed label printed over an empty field. A person read it as a code
 | already chosen, typed their local number, and was told the code was
 | unknown.
 |
 | The rule was right and stays exactly as it was. What changed is that the
 | screen now holds what it shows: the code is written into the field itself,
 | and the button reads the field rather than a default.
 |
 | The browser half of that is held in a real browser rather than here — a
 | button reading an input is not a thing Pest can see. What is held here is
 | the half that reaches the database, and the one refusal the prefill would
 | otherwise have created.
 */

it('still refuses a number with no country code at all', function () {
    // The rule this task does not relax: a Syrian 0991234567 and a Jordanian
    // 0791234567 must never hash to one donor.
    $failed = Validator::make(
        ['phone' => '997365303'],
        ['phone' => [IdentityFormat::phoneRule()]],
    )->fails();

    expect($failed)->toBeTrue();
});

it('takes the number the screen now produces', function () {
    // What the field holds after the prefill and a local number typed after
    // it — which is what the donor on 5 December meant to send.
    $failed = Validator::make(
        ['phone' => '+963 997365303'],
        ['phone' => [IdentityFormat::phoneRule()]],
    )->fails();

    expect($failed)->toBeFalse()
        ->and(IdentityFormat::msisdn('+963 997365303'))->toBe('963997365303');
});

it('reads a field left on its code alone as a field nobody filled in', function () {
    // The prefill writes «+963 » into the box. On an optional telephone that
    // would otherwise turn «left alone» into «too short» and refuse a
    // donation over a box the donor never touched.
    expect(IdentityFormat::isBareDialCode('+963 '))->toBeTrue()
        ->and(IdentityFormat::isBareDialCode('963'))->toBeTrue()
        ->and(IdentityFormat::isBareDialCode('+1'))->toBeTrue()
        ->and(IdentityFormat::isBareDialCode('+963 997365303'))->toBeFalse();

    $failed = Validator::make(
        ['phone' => '+963 '],
        ['phone' => ['nullable', IdentityFormat::phoneRule()]],
    )->fails();

    expect($failed)->toBeFalse();
});

it('still refuses a number that is far too short to be one', function () {
    // A bare code reads as empty; «+963 12» does not.
    $failed = Validator::make(
        ['phone' => '+963 12'],
        ['phone' => [IdentityFormat::phoneRule()]],
    )->fails();

    expect($failed)->toBeTrue();
});

it('shows the code the field holds, not a default printed over it', function () {
    $source = file_get_contents(resource_path('views/components/phone-field.blade.php'));

    /*
     | The button used to print `{{ $default }}` whatever the field held. It
     | reads the field now, and the field is given the default to hold rather
     | than a label drawn above it — so the two cannot disagree, which is the
     | whole of what went wrong.
     */
    expect($source)->toContain('x-text="dial"')
        ->and($source)->toContain('dispatchEvent(new Event(\'input\'')
        ->and($source)->toContain('@input="sync()"');
});
