<?php

use App\Models\AuditLog;
use App\Models\BreakGlassGrant;
use App\Models\Setting;

/*
 | T-356 — «كسر الزجاج»: باسم فاعله ومدة وسبب.
 |
 | A permission the role does not hold, opened for one named person, for a
 | stated number of hours, because somebody wrote down why. Every word of that
 | is a condition, and the rows below are mostly the refusals: break glass
 | without a record is not break glass, it is a wider permission that nobody
 | can see.
 |
 | The two it may never reach are the two that keep roles apart. The oversight
 | committee writes nothing and the technical account decides nothing, and a
 | rule that can be set aside for four hours was never a rule.
 */

beforeEach(function () {
    seedCore();

    // The association names who may open one. Until they do, nobody can.
    Setting::put('break_glass_roles', ['executive_director']);
    Setting::forgetLoaded();

    $this->director = userWithRole('executive_director');
    $this->officer = userWithRole('case_officer');
});

function openGlass(array $overrides = []): BreakGlassGrant
{
    return BreakGlassGrant::create(array_merge([
        'user_id' => test()->officer->getKey(),
        'permission_key' => 'approve_disbursement',
        'reason_ar' => 'صرف عاجل لأسرة بلا مأوى والمسار العادي يحتاج يومين',
        'granted_by' => test()->director->getKey(),
        'starts_at' => now(),
        'expires_at' => now()->addHours(2),
    ], $overrides));
}

it('opens a key the role does not hold', function () {
    expect($this->officer->can_('approve_disbursement'))->toBeFalse();

    openGlass();
    $this->officer->forgetGrants();

    expect($this->officer->can_('approve_disbursement'))->toBeTrue();
});

it('opens that key and no other', function () {
    openGlass();
    $this->officer->forgetGrants();

    expect($this->officer->can_('approve_disbursement'))->toBeTrue()
        ->and($this->officer->can_('execute_disbursement'))->toBeFalse()
        ->and($this->officer->can_('manage_users'))->toBeFalse();
});

it('closes itself when its hours are up', function () {
    $grant = openGlass();
    $this->officer->forgetGrants();
    expect($this->officer->can_('approve_disbursement'))->toBeTrue();

    $this->travelTo(now()->addHours(3));
    $this->officer->forgetGrants();

    // Nobody has to remember to close it. That is the whole of `expires_at`
    // being NOT NULL.
    expect($this->officer->can_('approve_disbursement'))->toBeFalse()
        ->and($grant->fresh()->isOpen())->toBeFalse();
});

it('closes at once when somebody closes it', function () {
    $grant = openGlass();
    $this->officer->forgetGrants();
    expect($this->officer->can_('approve_disbursement'))->toBeTrue();

    $grant->update(['revoked_at' => now(), 'revoked_by' => $this->director->getKey()]);
    $this->officer->forgetGrants();

    expect($this->officer->can_('approve_disbursement'))->toBeFalse();
});

it('does not open before it starts', function () {
    openGlass(['starts_at' => now()->addHour(), 'expires_at' => now()->addHours(2)]);
    $this->officer->forgetGrants();

    expect($this->officer->can_('approve_disbursement'))->toBeFalse();
});

/*
 | The two rules it never reaches.
 */

it('never lets the oversight committee write', function () {
    $council = userWithRole('council');

    openGlass(['user_id' => $council->getKey(), 'permission_key' => 'approve_case']);
    $council->forgetGrants();

    // Hard rule 1. If four hours of anything could lift it, the committee's
    // independence was never a property of the system.
    expect($council->can_('approve_case'))->toBeFalse();
});

it('never lets the technical account decide', function () {
    $admin = userWithRole('admin');

    openGlass(['user_id' => $admin->getKey(), 'permission_key' => 'approve_case']);
    $admin->forgetGrants();

    // T-105 — «ليس له أي صلاحية اتخاذ قرار». A grant widens a working role;
    // it does not turn the account that prepares the system into one.
    expect($admin->can_('approve_case'))->toBeFalse();
});

/*
 | What a row must say before it is a row.
 */

it('refuses a grant with no end', function () {
    expect(fn () => openGlass(['expires_at' => null]))
        ->toThrow(RuntimeException::class, __('sanabel.break_glass.needs_an_end'));

    expect(BreakGlassGrant::count())->toBe(0);
});

it('refuses a grant longer than the association allows', function () {
    Setting::put('break_glass_max_hours', 4);
    Setting::forgetLoaded();

    expect(fn () => openGlass(['expires_at' => now()->addHours(9)]))
        ->toThrow(RuntimeException::class);

    expect(BreakGlassGrant::count())->toBe(0);
});

it('refuses a grant with no reason written on it', function () {
    expect(fn () => openGlass(['reason_ar' => '   ']))
        ->toThrow(RuntimeException::class, __('sanabel.break_glass.needs_a_reason'));
});

it('refuses a key that is not in the matrix at all', function () {
    // A typo must not become an authority.
    expect(fn () => openGlass(['permission_key' => 'approve_everything']))
        ->toThrow(RuntimeException::class, __('sanabel.break_glass.unknown_permission'));
});

/*
 | Who may open one.
 */

it('lets nobody open one until the association names who may', function () {
    Setting::put('break_glass_roles', []);
    Setting::forgetLoaded();

    // The same answer `security_alert_roles` gives: an authority nobody was
    // named for is not an authority.
    expect(BreakGlassGrant::mayGrant($this->director))->toBeFalse()
        ->and(BreakGlassGrant::mayGrant(userWithRole('admin')))->toBeFalse();
});

it('lets only the roles they named open one', function () {
    expect(BreakGlassGrant::mayGrant($this->director))->toBeTrue()
        ->and(BreakGlassGrant::mayGrant($this->officer))->toBeFalse()
        ->and(BreakGlassGrant::mayGrant(userWithRole('admin')))->toBeFalse();
});

it('never lets a grant be edited or removed', function () {
    $grant = openGlass();

    // Editing the row is editing the record. It is closed early instead,
    // which is its own column and its own line in the log.
    expect($this->director->can('update', $grant))->toBeFalse()
        ->and($this->director->can('delete', $grant))->toBeFalse()
        ->and($this->director->can('forceDelete', $grant))->toBeFalse();
});

/*
 | And the record.
 */

it('writes down that it was opened', function () {
    $this->actingAs($this->director);

    openGlass();

    expect(AuditLog::where('entity_type', BreakGlassGrant::class)
        ->where('action', 'created')->count())->toBe(1);
});

it('writes down the first time somebody leans on it', function () {
    $grant = openGlass();
    $this->officer->forgetGrants();

    $this->officer->can_('approve_disbursement');

    $used = AuditLog::where('action', 'break_glass_used')->get();

    expect($used)->toHaveCount(1)
        ->and($used->first()->actor_id)->toBe($this->officer->getKey())
        ->and($used->first()->after_json['permission_key'])->toBe('approve_disbursement')
        ->and($grant->fresh()->used_count)->toBe(1)
        ->and($grant->fresh()->last_used_at)->not->toBeNull();
});

it('writes it down once a request, not once a question', function () {
    openGlass();
    $this->officer->forgetGrants();

    // A page asks `has()` hundreds of times — a list of twenty-five families
    // asks roughly three hundred. An audit row for each would bury the one
    // line an auditor is looking for under whatever page happened to be open.
    foreach (range(1, 50) as $ignored) {
        $this->officer->can_('approve_disbursement');
    }

    expect(AuditLog::where('action', 'break_glass_used')->count())->toBe(1);
});

it('says nothing happened when nobody used it', function () {
    // `fresh()` because the counter's zero is the database's default, and a
    // model that has just been written has not read it back.
    $grant = openGlass()->fresh();

    expect($grant->used_count)->toBe(0)
        ->and($grant->last_used_at)->toBeNull()
        ->and(AuditLog::where('action', 'break_glass_used')->count())->toBe(0);
});
