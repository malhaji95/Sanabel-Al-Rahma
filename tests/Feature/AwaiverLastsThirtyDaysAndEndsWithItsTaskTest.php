<?php

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\BeneficiaryResource\Pages\ViewBeneficiary;
use App\Models\AuditLog;
use App\Models\ConflictWaiver;
use App\Models\ExceptionalAccess;
use App\Models\Setting;
use App\Services\ConflictOfInterest;
use App\Services\ExceptionReview;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 | T-466 — the association, 15 December, on conflict of interest:
 | «موافقون على مدة 30 يوماً كحد أقصى للاستثناء، مع توثيق السبب والاعتماد
 | وإنهاء الاستثناء عند انتهاء المهمة، ومراجعة الملف من شخص مستقل».
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->case = familyOf($this->region, adults: 1, children: 0);

    $this->officer = userWithRole('case_officer', ['region_id' => $this->region->id]);
    $this->director = userWithRole('executive_director');
    $this->chair = userWithRole('board_director');
    $this->conflict = app(ConflictOfInterest::class);

    $this->conflict->declare($this->case, $this->officer, true, 'other_kin', 'ابن خالتي.');
});

function grantWaiver($test, Carbon $until): ConflictWaiver
{
    return $test->conflict->waive($test->case, $test->officer, $test->director, 'لا باحث مستقلّ في المنطقة.', $until);
}

function onTheFile($test, $user)
{
    passTwoFactor();
    $test->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return Livewire::test(ViewBeneficiary::class, ['record' => $test->case->getRouteKey()]);
}

it('refuses a thirty-first day, and grants thirty counting today', function () {
    expect(fn () => grantWaiver($this, Carbon::today()->addDays(30)))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_too_long', [
            'days' => 30,
            'date' => Carbon::today()->addDays(29)->toDateString(),
        ]));

    expect(ConflictWaiver::count())->toBe(0)
        ->and($this->conflict->isBarred($this->case, $this->officer))->toBeTrue();

    $waiver = grantWaiver($this, Carbon::today()->addDays(29));

    expect($waiver->expires_on->toDateString())->toBe(Carbon::today()->addDays(29)->toDateString())
        ->and($this->conflict->isBarred($this->case, $this->officer))->toBeFalse();
});

it('holds the ceiling on every write, not only through the service', function () {
    expect(fn () => ConflictWaiver::create([
        'beneficiary_id' => $this->case->id,
        'user_id' => $this->officer->id,
        'granted_by' => $this->director->id,
        'reason_ar' => 'مباشرة.',
        'granted_at' => now(),
        'expires_on' => Carbon::today()->addDays(45),
    ]))->toThrow(RuntimeException::class);

    $waiver = grantWaiver($this, Carbon::today()->addWeek());

    expect(fn () => $waiver->update(['expires_on' => Carbon::today()->addDays(60)]))
        ->toThrow(RuntimeException::class);

    expect($waiver->fresh()->expires_on->toDateString())->toBe(Carbon::today()->addWeek()->toDateString());
});

it('leaves a waiver already written with a longer term as it was, and still ends and reviews it', function () {
    // Written before the ceiling: straight into the table, as it stood.
    $id = DB::table('conflict_waivers')->insertGetId([
        'beneficiary_id' => $this->case->id,
        'user_id' => $this->officer->id,
        'granted_by' => $this->director->id,
        'reason_ar' => 'قبل السقف.',
        'granted_at' => now(),
        'expires_on' => Carbon::today()->addDays(90)->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($this->conflict->isBarred($this->case, $this->officer))->toBeFalse();

    $this->conflict->endWaiver(ConflictWaiver::findOrFail($id), $this->director);

    app(ExceptionReview::class)->record(
        ExceptionalAccess::findOrFail('conflict_waiver-'.$id), $this->chair, 'انتهت المهمة.',
    );

    $waiver = ConflictWaiver::findOrFail($id);

    expect($waiver->expires_on->toDateString())->toBe(Carbon::today()->addDays(90)->toDateString())
        ->and($waiver->reviewed_by)->toBe($this->chair->id);
});

it('takes a shorter ceiling from the settings screen, and nothing outside one to thirty', function () {
    Setting::put('conflict_waiver_max_days', 7);
    Setting::forgetLoaded();

    expect(fn () => grantWaiver($this, Carbon::today()->addDays(7)))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_too_long', [
            'days' => 7,
            'date' => Carbon::today()->addDays(6)->toDateString(),
        ]));

    grantWaiver($this, Carbon::today()->addDays(6));

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $screen = fn () => Livewire::actingAs(userWithRole('admin'))->test(ManageSettings::class);

    foreach ([0, 31] as $days) {
        $screen()->fillForm(['conflict_waiver_max_days' => $days])->call('save')
            ->assertHasFormErrors(['conflict_waiver_max_days']);
    }

    $screen()->fillForm(['conflict_waiver_max_days' => 30])->call('save')->assertHasNoFormErrors();
    Setting::forgetLoaded();

    expect(ConflictWaiver::maxDays())->toBe(30);
});

it('does not let the file screen grant past the ceiling', function () {
    onTheFile($this, $this->director)
        ->callAction('waive_conflict', [
            'user_id' => $this->officer->id,
            'reason_ar' => 'شهران.',
            'expires_on' => Carbon::today()->addDays(30)->toDateString(),
        ])
        ->assertHasActionErrors(['expires_on']);

    expect(ConflictWaiver::count())->toBe(0);
});

it('ends a waiver when its task is done, writes who and when, and bars the hand again', function () {
    $waiver = grantWaiver($this, Carbon::today()->addDays(20));
    $this->conflict->guard($this->case, $this->officer, 'approve');

    $this->travel(2)->days();

    onTheFile($this, $this->director)
        ->assertActionVisible('end_conflict_waiver')
        ->callAction('end_conflict_waiver', ['waiver_id' => $waiver->id])
        ->assertNotified(__('sanabel.conflict.waiver_ended'));

    $waiver->refresh();

    expect($waiver->revoked_by)->toBe($this->director->id)
        ->and($waiver->revoked_at?->isSameMinute(now()))->toBeTrue()
        ->and($waiver->deleted_at)->toBeNull()
        ->and($this->conflict->isBarred($this->case, $this->officer))->toBeTrue();

    expect(fn () => $this->conflict->guard($this->case, $this->officer, 'approve'))
        ->toThrow(RuntimeException::class);

    $entry = AuditLog::where('entity_type', ConflictWaiver::class)
        ->where('entity_id', $waiver->id)->where('action', 'updated')->latest('id')->first();

    expect($entry?->after_json['revoked_by'] ?? null)->toBe($this->director->id);

    // Ended, so the report says so and its review may be written now.
    $access = ExceptionalAccess::findOrFail('conflict_waiver-'.$waiver->id);

    expect($access->state())->toBe('revoked')
        ->and($access->hasEnded())->toBeTrue()
        ->and($this->chair->can('review', $access))->toBeTrue();

    onTheFile($this, $this->director)->assertActionHidden('end_conflict_waiver');
});

it('keeps ending to the holders of the key, and refuses to end what has ended', function () {
    $waiver = grantWaiver($this, Carbon::today()->addDays(3));

    onTheFile($this, $this->officer)->assertActionHidden('end_conflict_waiver');

    expect(fn () => $this->conflict->endWaiver($waiver, $this->officer))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_end_not_permitted'));

    $this->conflict->endWaiver($waiver, $this->director);

    expect(fn () => $this->conflict->endWaiver($waiver, $this->director))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_already_ended'));

    // A term that ran out is ended as well.
    $other = userWithRole('case_officer', ['region_id' => $this->region->id]);
    $this->conflict->declare($this->case, $other, true, 'neighbour');
    $ranOut = $this->conflict->waive($this->case, $other, $this->director, 'ليوم.', Carbon::today());
    $this->travel(2)->days();

    expect(fn () => $this->conflict->endWaiver($ranOut, $this->director))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_already_ended'));
});

it('does not grant again over a waiver ended early until its review is written, then starts clean', function () {
    $waiver = grantWaiver($this, Carbon::today()->addDays(10));
    $this->conflict->endWaiver($waiver, $this->director);

    expect(fn () => grantWaiver($this, Carbon::today()->addDays(5)))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_previous_unreviewed'));

    app(ExceptionReview::class)->record(
        ExceptionalAccess::findOrFail('conflict_waiver-'.$waiver->id), $this->chair, 'أُنهي بانتهاء المهمة.',
    );

    $again = grantWaiver($this, Carbon::today()->addDays(5));

    expect($again->id)->toBe($waiver->id)
        ->and($again->revoked_at)->toBeNull()
        ->and($again->revoked_by)->toBeNull()
        ->and($this->conflict->isBarred($this->case, $this->officer))->toBeFalse();
});

it('refuses an ending with no hand behind it in the database', function () {
    $waiver = grantWaiver($this, Carbon::today()->addDays(5));

    expect(fn () => DB::table('conflict_waivers')->where('id', $waiver->id)->update(['revoked_at' => now()]))
        ->toThrow(QueryException::class);
});

it('refuses an empty term on any write that touches the term', function () {
    // T-468 — an empty term lifts the bar for ever.
    expect(fn () => ConflictWaiver::create([
        'beneficiary_id' => $this->case->id,
        'user_id' => $this->officer->id,
        'granted_by' => $this->director->id,
        'reason_ar' => 'مباشرة.',
        'granted_at' => now(),
        'expires_on' => null,
    ]))->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_expiry_required'));

    $waiver = grantWaiver($this, Carbon::today()->addWeek());

    expect(fn () => $waiver->update(['expires_on' => null]))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_expiry_required'));

    expect($waiver->fresh()->expires_on)->not->toBeNull()
        ->and(ConflictWaiver::count())->toBe(1);
});

it('counts the thirty days from today when the grant is dated ahead', function () {
    // T-468 — a grant dated a year ahead would stretch the term from then.
    expect(fn () => ConflictWaiver::create([
        'beneficiary_id' => $this->case->id,
        'user_id' => $this->officer->id,
        'granted_by' => $this->director->id,
        'reason_ar' => 'مباشرة.',
        'granted_at' => now()->addYear(),
        'expires_on' => Carbon::today()->addYear()->addDays(20),
    ]))->toThrow(RuntimeException::class);

    expect(ConflictWaiver::count())->toBe(0)
        ->and($this->conflict->isBarred($this->case, $this->officer))->toBeTrue();
});

it('does not grant a fresh thirty days on top of a waiver still in force', function () {
    // T-468 — ended, read, then granted again: never stacked.
    grantWaiver($this, Carbon::today()->addDays(29));

    $this->travel(28)->days();

    expect(fn () => grantWaiver($this, Carbon::today()->addDays(29)))
        ->toThrow(RuntimeException::class, __('sanabel.conflict.waiver_still_in_force', [
            'date' => Carbon::today()->addDay()->toDateString(),
        ]));

    expect(ConflictWaiver::sole()->expires_on->toDateString())->toBe(Carbon::today()->addDay()->toDateString());
});
