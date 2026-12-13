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
