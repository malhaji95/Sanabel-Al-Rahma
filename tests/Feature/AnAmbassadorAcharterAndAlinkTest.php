<?php

use App\Models\Ambassador;
use App\Models\AuditLog;
use Illuminate\Database\QueryException;

/*
 | T-363 — سفير سنابل الوفاء: الحساب, والميثاق, والرابط.
 |
 | The first of the two stages our reading of the association's V4.1 document
 | proposed and they approved — the one we said waits on nothing. An
 | ambassador here is a relationship and not a score: the points, the sunbula
 | and the levels are the second stage, and they wait on values the
 | association still owes.
 |
 | Three rules carry the whole of it, and each is held in the model rather
 | than on the screen that happens to be open, because a screen is one way in
 | and a seeder, a console command and a test are three more.
 */

beforeEach(function () {
    seedCore();
    $this->person = userWithRole('donor');
});

function anAmbassador(array $overrides = []): Ambassador
{
    return Ambassador::create(array_merge([
        'user_id' => test()->person->getKey(),
        'charter_version' => 'v1',
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ], $overrides));
}

it('starts waiting, not active', function () {
    // Signing the charter is not the same act as the association letting
    // somebody speak for it.
    expect(anAmbassador()->status)->toBe(Ambassador::PENDING);
});

it('mints a link nobody else holds', function () {
    $first = anAmbassador();
    $second = Ambassador::create([
        'user_id' => userWithRole('donor')->getKey(),
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ]);

    expect($first->code)->toHaveLength(10)
        ->and($second->code)->not->toBe($first->code);
});

it('never lets the link change', function () {
    $ambassador = anAmbassador();
    $minted = $ambassador->code;

    /*
     | «الرابط الشخصي الثابت» — printed on a card and sent to fifty people.
     | Two layers, and the test holds both: the column is not fillable, so a
     | form that posts it changes nothing and says nothing; and the model
     | refuses it outright, so a path that reaches past the form is refused
     | by name rather than silently obeyed.
     */
    $ambassador->update(['code' => 'SOMETHINGELSE']);

    expect($ambassador->fresh()->code)->toBe($minted);

    expect(fn () => $ambassador->forceFill(['code' => 'SOMETHINGELSE'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.ambassador.code_is_permanent'));

    expect($ambassador->fresh()->code)->toBe($minted);
});

it('refuses to activate an account that has not signed', function () {
    $ambassador = anAmbassador(['charter_accepted_at' => null]);

    expect(fn () => $ambassador->update(['status' => Ambassador::ACTIVE]))
        ->toThrow(RuntimeException::class, __('sanabel.ambassador.needs_the_charter'));

    expect($ambassador->fresh()->status)->toBe(Ambassador::PENDING);
});

it('refuses privacy unsigned just as firmly', function () {
    $ambassador = anAmbassador(['privacy_accepted_at' => null]);

    expect(fn () => $ambassador->update(['status' => Ambassador::ACTIVE]))
        ->toThrow(RuntimeException::class);
});

it('refuses a row created active without them', function () {
    // The guard asks on the way in as well as on the way through: a row
    // written active would otherwise walk straight past it.
    expect(fn () => anAmbassador([
        'status' => Ambassador::ACTIVE,
        'charter_accepted_at' => null,
    ]))->toThrow(RuntimeException::class);

    expect(Ambassador::count())->toBe(0);
});

it('activates one that has', function () {
    $ambassador = anAmbassador();

    $ambassador->update(['status' => Ambassador::ACTIVE, 'activated_at' => now()]);

    expect($ambassador->fresh()->isActive())->toBeTrue();
});

it('refuses a status nobody declared', function () {
    $ambassador = anAmbassador();

    expect(fn () => $ambassador->update(['status' => 'gold']))
        ->toThrow(RuntimeException::class, __('sanabel.ambassador.unknown_status'));
});

it('keeps one ambassadorship to an account', function () {
    anAmbassador();

    expect(fn () => anAmbassador())->toThrow(QueryException::class);
});

it('writes down every step of it', function () {
    $this->actingAs(userWithRole('executive_director'));

    $ambassador = anAmbassador();
    $ambassador->update(['status' => Ambassador::ACTIVE]);

    expect(AuditLog::where('entity_type', Ambassador::class)->count())->toBeGreaterThanOrEqual(2);
});

it('is never deleted, only closed', function () {
    $director = userWithRole('executive_director');
    $ambassador = anAmbassador();

    // What they brought keeps pointing at a row that still exists.
    expect($director->can('delete', $ambassador))->toBeFalse()
        ->and($director->can('forceDelete', $ambassador))->toBeFalse();

    $ambassador->update(['status' => Ambassador::CLOSED, 'closed_at' => now()]);

    expect($ambassador->fresh()->status)->toBe(Ambassador::CLOSED)
        ->and($ambassador->fresh()->trashed())->toBeFalse();
});

it('stops the register being edited once it is closed', function () {
    $director = userWithRole('executive_director');
    $ambassador = anAmbassador();
    $ambassador->update(['status' => Ambassador::CLOSED]);

    expect($director->can('update', $ambassador->fresh()))->toBeFalse();
});

it('shows no points anywhere, because there are none yet', function () {
    // «لوحة ادارة بالاعداد لا بالنقاط». The rule behind a point has not been
    // set by the association, and a number on a screen before its rule exists
    // is a number somebody acts on.
    $source = file_get_contents(app_path('Filament/Resources/AmbassadorResource.php'));

    // The comments explain why there are no points, so they are taken out
    // before looking: a rule that fails on its own explanation is a rule
    // somebody deletes.
    $code = preg_replace(['~/\*.*?\*/~s', '~//[^\n]*~'], '', $source);

    expect($code)->not->toContain('points')
        ->and($code)->not->toContain('sunbula')
        ->and($code)->toContain('donations_brought');
});
