<?php

use App\Filament\Resources\ExceptionalAccessResource;
use App\Filament\Resources\ExceptionalAccessResource\Pages\ListExceptionalAccesses;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\BreakGlassGrant;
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
 | T-423 — phase two, «تضارب المصالح والاستثناءات والوصول الطارئ»:
 | «إقرارات COI، منع الإجراءات عند التعارض، Exception مؤقت بمدة، Break-glass
 | للحالات الطارئة، تدقيق إلزامي لاحق، وتقارير الاستثناءات.»
 |
 | Acceptance: «أي وصول استثنائي ينتهي تلقائيًا ويظهر في تقرير مستقل.»
 |
 | Both kinds already ended by themselves. Nobody read one again once it had,
 | and no single screen listed them.
 */

beforeEach(function () {
    seedCore();

    Setting::put('security_alert_roles', ['oversight_director']);
    Setting::forgetLoaded();

    $this->chair = userWithRole('board_director');
    $this->deputy = userWithRole('deputy_board_director');
    $this->director = userWithRole('executive_director');
    $this->officer = userWithRole('case_officer');
    $this->overseer = userWithRole('oversight_director');
});

function exceptionGrant(int $userId, int $grantedBy, int $hours = 2): BreakGlassGrant
{
    return BreakGlassGrant::create([
        'user_id' => $userId,
        'permission_key' => 'approve_disbursement',
        'reason_ar' => 'صرف عاجل لأسرة بلا مأوى',
        'granted_by' => $grantedBy,
        'starts_at' => now(),
        'expires_at' => now()->addHours($hours),
    ]);
}

function exceptionWaiver($test, ?Carbon $until = null): ConflictWaiver
{
    $region = regionWithRates();
    $case = familyOf($region, adults: 1, children: 0);

    app(ConflictOfInterest::class)->declare($case, $test->officer, true, 'other_kin', 'ابن خالتي.');

    return app(ConflictOfInterest::class)->waive(
        $case, $test->officer, $test->director, 'الملف عاجل ولا بديل اليوم.', $until ?? Carbon::today()->addWeek(),
    );
}

function accessFor($row): ExceptionalAccess
{
    $kind = $row instanceof BreakGlassGrant ? 'break_glass' : 'conflict_waiver';

    return ExceptionalAccess::findOrFail($kind.'-'.$row->id);
}

function exceptionsReport($user)
{
    passTwoFactor();
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return Livewire::test(ListExceptionalAccesses::class);
}

it('lists emergency grants and conflict waivers together in one report, newest first', function () {
    $grant = exceptionGrant($this->officer->id, $this->director->id);

    $this->travel(5)->minutes();
    $waiver = exceptionWaiver($this);

    exceptionsReport($this->overseer)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([accessFor($waiver), accessFor($grant)], inOrder: true);
});

it('ends an exception by itself and says so in the report', function () {
    $grant = exceptionGrant($this->officer->id, $this->director->id);
    $revoked = exceptionGrant($this->deputy->id, $this->director->id);
    $revoked->update(['revoked_at' => now(), 'revoked_by' => $this->director->id]);
    $waiver = exceptionWaiver($this, Carbon::today());

    expect(accessFor($grant)->state())->toBe('open')
        ->and(accessFor($revoked)->state())->toBe('revoked')
        // The last day named is inside the term.
        ->and(accessFor($waiver)->state())->toBe('open');

    $this->travel(3)->hours();
    expect(accessFor($grant)->state())->toBe('expired');

    $this->travelTo(Carbon::tomorrow()->addHour());
    expect(accessFor($waiver)->state())->toBe('expired');
});

it('opens the report to the oversight readers and to nobody else', function () {
    foreach ([$this->overseer, userWithRole('council'), $this->chair, userWithRole('admin')] as $user) {
        expect($user->can('viewAny', ExceptionalAccess::class))->toBeTrue($user->role->key.' should read it');
    }

    foreach ([$this->officer, $this->director, userWithRole('area_supervisor')] as $user) {
        expect($user->can('viewAny', ExceptionalAccess::class))->toBeFalse($user->role->key.' should not');
    }
});

it('counts an ended unreviewed exception and not an open one', function () {
    $ended = exceptionGrant($this->officer->id, $this->director->id);
    $this->travel(3)->hours();
    $open = exceptionGrant($this->deputy->id, $this->director->id);

    expect(ExceptionalAccessResource::getNavigationBadge())->toBe('1');

    exceptionsReport($this->overseer)
        ->filterTable('review', 'awaiting')
        ->assertCanSeeTableRecords([accessFor($ended)])
        ->assertCanNotSeeTableRecords([accessFor($open)]);
});

it('records who reviewed, when, and why, and writes it to the audit log', function () {
    $grant = exceptionGrant($this->officer->id, $this->director->id);
    $this->travel(3)->hours();

    exceptionsReport($this->chair)
        ->callTableAction('review', accessFor($grant), ['review_note_ar' => 'استُعملت مرة واحدة لصرف موثّق.'])
        ->assertHasNoTableActionErrors();

    $grant->refresh();

    expect($grant->reviewed_by)->toBe($this->chair->id)
        ->and($grant->reviewed_at)->not->toBeNull()
        ->and($grant->review_note_ar)->toBe('استُعملت مرة واحدة لصرف موثّق.');

    $entry = AuditLog::where('entity_type', BreakGlassGrant::class)
        ->where('entity_id', $grant->id)->where('action', 'updated')->latest('id')->first();

    expect($entry?->after_json['reviewed_by'] ?? null)->toBe($this->chair->id)
        ->and(ExceptionalAccessResource::getNavigationBadge())->toBeNull();
});

it('refuses the review to whoever held the exception and whoever granted it', function () {
    $grant = exceptionGrant($this->deputy->id, $this->chair->id);
    $this->travel(3)->hours();
    $access = accessFor($grant);

    expect($this->chair->can('review', $access))->toBeFalse()
        ->and($this->deputy->can('review', $access))->toBeFalse();

    expect(fn () => app(ExceptionReview::class)->record($access, $this->chair, 'أراجع ما منحته.'))
        ->toThrow(RuntimeException::class, __('sanabel.exceptions.not_independent'));

    expect(fn () => app(ExceptionReview::class)->record($access, $this->deputy, 'أراجع ما حملته.'))
        ->toThrow(RuntimeException::class, __('sanabel.exceptions.not_independent'));

    // And the database refuses it on any other way in.
    expect(fn () => DB::table('break_glass_grants')->where('id', $grant->id)->update([
        'reviewed_at' => now(), 'reviewed_by' => $this->chair->id, 'review_note_ar' => 'من الباب الخلفي.',
    ]))->toThrow(QueryException::class);
});

it('refuses to review an exception still open, or one already reviewed', function () {
    $grant = exceptionGrant($this->officer->id, $this->director->id);

    expect($this->chair->can('review', accessFor($grant)))->toBeFalse();
    expect(fn () => app(ExceptionReview::class)->record(accessFor($grant), $this->chair, 'مبكراً.'))
        ->toThrow(RuntimeException::class, __('sanabel.exceptions.not_ended'));

    $this->travel(3)->hours();
    $access = accessFor($grant);

    app(ExceptionReview::class)->record($access, $this->chair, 'في محلّه.');

    expect(fn () => app(ExceptionReview::class)->record($access, $this->deputy, 'مرة ثانية.'))
        ->toThrow(RuntimeException::class, __('sanabel.exceptions.already_reviewed'));

    expect($grant->refresh()->reviewed_by)->toBe($this->chair->id);
});

it('refuses a review with no note', function () {
    $grant = exceptionGrant($this->officer->id, $this->director->id);
    $this->travel(3)->hours();

    expect(fn () => app(ExceptionReview::class)->record(accessFor($grant), $this->chair, '   '))
        ->toThrow(RuntimeException::class, __('sanabel.exceptions.note_required'));

    expect($grant->refresh()->reviewed_at)->toBeNull();
});

it('lets the oversight committee read the report but not write in it', function () {
    $grant = exceptionGrant($this->officer->id, $this->director->id);
    $this->travel(3)->hours();
    $access = accessFor($grant);

    expect($this->overseer->can('viewAny', ExceptionalAccess::class))->toBeTrue()
        ->and($this->overseer->can('review', $access))->toBeFalse();

    expect(fn () => app(ExceptionReview::class)->record($access, $this->overseer, 'قرأته.'))
        ->toThrow(RuntimeException::class, __('sanabel.exceptions.not_permitted'));
});

it('starts a waiver granted again unreviewed', function () {
    $waiver = exceptionWaiver($this, Carbon::today()->addDay());

    $this->travel(3)->days();
    app(ExceptionReview::class)->record(accessFor($waiver), $this->chair, 'انتهى ولم يُستعمل.');
    expect($waiver->refresh()->reviewed_by)->toBe($this->chair->id);

    app(ConflictOfInterest::class)->waive(
        $waiver->beneficiary, $this->officer, $this->director, 'عاد الملف عاجلاً.', Carbon::today()->addWeek(),
    );

    $waiver->refresh();

    expect($waiver->reviewed_at)->toBeNull()
        ->and($waiver->reviewed_by)->toBeNull()
        ->and($waiver->review_note_ar)->toBeNull()
        ->and(accessFor($waiver)->state())->toBe('open');
});

it('alerts the named desk once when an ended exception stays unreviewed past the setting', function () {
    Setting::put('exception_review_days', 3);
    Setting::forgetLoaded();

    $grant = exceptionGrant($this->officer->id, $this->director->id);
    $this->travel(3)->hours();
    $this->travel(2)->days();

    $this->artisan('sanabel:chase-exception-reviews')->assertSuccessful();
    expect(AppNotification::where('template_key', 'exception_review_overdue')->count())->toBe(0);

    $this->travel(2)->days();
    $this->artisan('sanabel:chase-exception-reviews')->assertSuccessful();

    $sent = AppNotification::where('template_key', 'exception_review_overdue')->get();

    expect($sent)->toHaveCount(2)
        ->and($sent->pluck('recipient_id')->unique()->all())->toBe([$this->overseer->id])
        ->and($sent->pluck('channel')->sort()->values()->all())->toBe(['email', 'in_app'])
        ->and($sent->first()->payload_json)->toBe(['ref' => 'break_glass-'.$grant->id]);

    $this->artisan('sanabel:chase-exception-reviews')->assertSuccessful();
    expect(AppNotification::where('template_key', 'exception_review_overdue')->count())->toBe(2);
});

it('still takes a review on a grant written under a longer ceiling than today\'s', function () {
    $grant = exceptionGrant($this->officer->id, $this->director->id, hours: 3);

    Setting::put('break_glass_max_hours', 1);
    Setting::forgetLoaded();

    $this->travel(4)->hours();

    app(ExceptionReview::class)->record(accessFor($grant), $this->chair, 'كُتبت تحت سقف أطول.');

    expect($grant->refresh()->reviewed_by)->toBe($this->chair->id);
});
