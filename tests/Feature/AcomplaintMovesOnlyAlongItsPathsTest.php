<?php

use App\Filament\Resources\ComplaintResource\Pages\EditComplaint;
use App\Models\Complaint;
use App\Services\ComplaintService;
use Livewire\Livewire;

/*
 | T-427 — phase two: «آلة الحالة الكاملة … والشكاوى»: every transition has
 | its conditions and an owner, and an unauthorised jump is refused (منع القفز
 | غير المصرح بين الحالات). And of complaints: «كل قرار واستئناف موثق».
 |
 | The status was a free select and the model took any value, so a settled
 | ticket could be clicked back to «in progress» and its answer rewritten, a
 | ticket could be «in progress» with nobody holding it, and a ticket could be
 | «resolved» with no answer written anywhere.
 */

beforeEach(function () {
    seedCore();
    $this->holder = userWithRole('case_officer');
});

/** A ticket standing at this status, put there without the rules under test. */
function ticketStandingAt(string $status): Complaint
{
    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'تأخر',
        'body_ar' => 'نص.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ]);

    $ticket->forceFill([
        'status' => $status,
        'owner_id' => test()->holder->id,
        'resolution_ar' => in_array($status, ['resolved', 'closed'], true) ? 'تمّ الرد.' : null,
    ])->saveQuietly();

    return $ticket->refresh();
}

it('moves a ticket forward along its paths', function (string $from, string $to) {
    $ticket = ticketStandingAt($from);

    $ticket->forceFill(['status' => $to, 'resolution_ar' => 'تمّ الرد.'])->save();

    expect($ticket->refresh()->status)->toBe($to);
})->with([
    ['new', 'assigned'],
    ['assigned', 'in_progress'],
    ['in_progress', 'awaiting_reporter'],
    ['awaiting_reporter', 'in_progress'],
    ['in_progress', 'resolved'],
    ['resolved', 'closed'],
]);

it('never reopens a settled ticket except by an appeal', function (string $from, string $to) {
    $ticket = ticketStandingAt($from);

    expect(fn () => $ticket->forceFill(['status' => $to])->save())
        ->toThrow(RuntimeException::class);

    expect($ticket->fresh()->status)->toBe($from);
})->with([
    ['resolved', 'in_progress'],
    ['resolved', 'new'],
    ['closed', 'resolved'],
    ['closed', 'new'],
]);

it('lets an appeal reopen a closed ticket', function () {
    $ticket = ticketStandingAt('closed');

    $appealed = app(ComplaintService::class)->appeal($ticket, 'لم يُنصفني الرد.');

    expect($appealed->status)->toBe('new')
        ->and($appealed->owner_id)->toBeNull();
});

it('refuses to walk a ticket backwards', function (string $from, string $to) {
    $ticket = ticketStandingAt($from);

    expect(fn () => $ticket->forceFill(['status' => $to])->save())
        ->toThrow(RuntimeException::class);

    expect($ticket->fresh()->status)->toBe($from);
})->with([
    ['in_progress', 'new'],
    ['awaiting_reporter', 'assigned'],
    ['assigned', 'new'],
]);

it('holds no ticket without an owner', function (string $to) {
    $ticket = ticketStandingAt('new');
    $ticket->forceFill(['owner_id' => null])->saveQuietly();

    expect(fn () => $ticket->forceFill(['status' => $to])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.needs_owner', [
            'status' => __('sanabel.complaint_status.'.$to),
        ]));

    expect($ticket->fresh()->status)->toBe('new');
})->with(['assigned', 'in_progress', 'awaiting_reporter']);

it('records no decision without its text', function (string $to) {
    $ticket = ticketStandingAt('in_progress');

    expect(fn () => $ticket->forceFill(['status' => $to, 'resolution_ar' => '  '])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.decision_text_required'));

    expect($ticket->fresh()->status)->toBe('in_progress');
})->with(['resolved', 'closed']);

it('offers on the edit screen only where the ticket may go', function () {
    expect(ticketStandingAt('resolved')->reachableStatuses())->toBe(['resolved', 'closed'])
        ->and(ticketStandingAt('closed')->reachableStatuses())->toBe(['closed']);

    $ticket = ticketStandingAt('resolved');

    $this->actingAs(userWithRole('deputy_executive_director'));

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->fillForm(['status' => 'in_progress'])
        ->call('save')
        ->assertHasFormErrors(['status']);

    expect($ticket->fresh()->status)->toBe('resolved');
});

it('says in Arabic which move was refused', function () {
    $ticket = ticketStandingAt('resolved');

    expect(fn () => $ticket->forceFill(['status' => 'in_progress'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.transition_refused', [
            'from' => 'تمّت المعالجة',
            'to' => 'قيد المعالجة',
        ]));
});

/*
 | T-429 — the investigator whose answer was appealed resolved it again: the
 | appeal clears the owner, «new → resolved» asked for none, so the check
 | against appealed_from_owner_id never ran, and the old answer was still on
 | the ticket to be saved a second time.
 */
it('lets nobody settle an appealed ticket without naming who, nor the desk that was appealed', function (string $to) {
    $investigator = userWithRole('deputy_executive_director');

    $ticket = ticketStandingAt('in_progress');
    $ticket->forceFill(['owner_id' => $investigator->id, 'status' => 'resolved', 'resolution_ar' => 'الجواب الأول'])->save();

    app(ComplaintService::class)->appeal($ticket, 'لم يُنصفني الرد.');

    // The appealed answer is no longer on the ticket to be saved again.
    expect($ticket->resolution_ar)->toBeNull();

    // Settling with nobody named is refused, even with the old answer retyped.
    expect(fn () => $ticket->forceFill(['status' => $to, 'resolution_ar' => 'الجواب الأول'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.needs_owner', [
            'status' => __('sanabel.complaint_status.'.$to),
        ]));

    // And naming the desk that was appealed is refused too.
    expect(fn () => $ticket->refresh()->forceFill(['owner_id' => $investigator->id, 'status' => $to, 'resolution_ar' => 'الجواب الأول'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.appeal_same_owner'));

    expect($ticket->fresh()->status)->toBe('new');
})->with(['resolved', 'closed']);

it('asks for an owner on the edit screen before an appealed ticket is settled', function () {
    $investigator = userWithRole('deputy_executive_director');

    $ticket = ticketStandingAt('in_progress');
    $ticket->forceFill(['owner_id' => $investigator->id, 'status' => 'resolved', 'resolution_ar' => 'الجواب الأول'])->save();
    app(ComplaintService::class)->appeal($ticket, 'لم يُنصفني الرد.');

    $this->actingAs($investigator);

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->assertFormSet(['resolution_ar' => null, 'owner_id' => null])
        ->fillForm(['status' => 'resolved', 'resolution_ar' => 'الجواب الأول'])
        ->call('save')
        ->assertHasFormErrors(['owner_id' => 'required']);

    expect($ticket->fresh()->status)->toBe('new');
});

/*
 | T-429, second round — a ticket settled with nobody named as owner left
 | appealed_from_owner_id empty, so the desk that settled it could name
 | itself on the appeal and settle it again.
 */
it('keeps the desk that settled an ownerless ticket off its appeal', function () {
    $desk = userWithRole('deputy_executive_director');

    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'تأخر',
        'body_ar' => 'نص.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ]);

    $this->actingAs($desk);
    $ticket->forceFill(['status' => 'resolved', 'resolution_ar' => 'جواب بلا مسؤول'])->save();

    auth()->logout();
    app(ComplaintService::class)->appeal($ticket->refresh(), 'لم يُنصفني الرد.');

    expect($ticket->appealed_from_owner_id)->toBe($desk->id);

    $this->actingAs($desk);

    expect(fn () => $ticket->refresh()->forceFill(['owner_id' => $desk->id, 'status' => 'resolved', 'resolution_ar' => 'جواب ثان'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.appeal_same_owner'));

    expect($ticket->fresh()->status)->toBe('new');
});

/*
 | T-429, second round — the check asked who owns the ticket, not who saves
 | it: the appealed desk named a colleague and pressed «resolved» itself.
 */
it('lets the appealed desk settle nothing by naming a colleague as owner', function () {
    $appealed = userWithRole('deputy_executive_director');
    $colleague = userWithRole('executive_director');

    $ticket = ticketStandingAt('in_progress');
    $ticket->forceFill(['owner_id' => $appealed->id, 'status' => 'resolved', 'resolution_ar' => 'الجواب الأول'])->save();
    app(ComplaintService::class)->appeal($ticket, 'لم يُنصفني الرد.');

    $this->actingAs($appealed);

    expect(fn () => $ticket->refresh()->forceFill(['owner_id' => $colleague->id, 'status' => 'resolved', 'resolution_ar' => 'جواب ثان'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.appeal_same_decider'));

    expect($ticket->fresh()->status)->toBe('new');

    $this->actingAs($colleague);
    $ticket->refresh()->forceFill(['owner_id' => $colleague->id, 'status' => 'resolved', 'resolution_ar' => 'جواب ثان'])->save();

    expect($ticket->fresh()->status)->toBe('resolved');
});

/*
 | T-429, third round — the hand that decided is not always the owner of the
 | time: a ticket owned by Y and resolved by X was appealed «from» Y, and X
 | could name himself and decide the appeal.
 */
it('keeps the hand that decided off the appeal when somebody else owned the ticket', function () {
    $decider = userWithRole('deputy_executive_director');

    $ticket = ticketStandingAt('in_progress');

    $this->actingAs($decider);
    $ticket->forceFill(['status' => 'resolved', 'resolution_ar' => 'جواب باسم المسؤول'])->save();

    auth()->logout();
    app(ComplaintService::class)->appeal($ticket->refresh(), 'لم يُنصفني الرد.');

    expect($ticket->appealed_from_owner_id)->toBe($this->holder->id);

    $this->actingAs($decider);

    expect(fn () => $ticket->refresh()->forceFill(['owner_id' => $decider->id, 'status' => 'resolved', 'resolution_ar' => 'جواب ثان'])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.appeal_same_owner'));

    expect($ticket->fresh()->status)->toBe('new');
});

/*
 | T-429, third round — «resolved → closed» by another hand is a filing, not
 | the decision: the desk that resolved the ticket stays off its appeal.
 */
it('reads the decision, not the closing, as the hand the appeal is from', function () {
    $decider = userWithRole('deputy_executive_director');
    $closer = userWithRole('executive_director');
    $independent = userWithRole('executive_director');

    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'تأخر',
        'body_ar' => 'نص.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ]);

    $this->actingAs($decider);
    $ticket->forceFill(['status' => 'resolved', 'resolution_ar' => 'جواب بلا مسؤول'])->save();

    $this->actingAs($closer);
    $ticket->forceFill(['status' => 'closed'])->save();

    auth()->logout();
    app(ComplaintService::class)->appeal($ticket->refresh(), 'لم يُنصفني الرد.');

    expect($ticket->appealed_from_owner_id)->toBe($decider->id);

    $this->actingAs($decider);

    expect(fn () => $ticket->refresh()->forceFill(['owner_id' => $decider->id, 'status' => 'resolved', 'resolution_ar' => 'جواب ثان'])->save())
        ->toThrow(RuntimeException::class);

    expect($ticket->fresh()->status)->toBe('new');

    $this->actingAs($independent);
    $ticket->refresh()->forceFill(['owner_id' => $independent->id, 'status' => 'resolved', 'resolution_ar' => 'جواب ثان'])->save();

    expect($ticket->fresh()->status)->toBe('resolved');
});
