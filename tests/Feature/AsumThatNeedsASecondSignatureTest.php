<?php

use App\Models\AppNotification;
use App\Models\Setting;
use App\Services\DisbursementService;

/*
 | T-359 — ت-٥: سقف الاعتماد بالمبلغ.
 |
 | The path money takes out already keeps the hands apart: whoever raises an
 | order cannot approve it, and every file on it is checked again at the
 | moment of signing. What it did not do was treat a large order differently
 | from a small one — a hundred thousand was signed exactly as a thousand was.
 |
 | Above a figure the association sets, one signature is not an approval.
 | Below it, and while they have set no figure at all, nothing about the path
 | changes: that is most of what is held below.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->officer = userWithRole('case_officer');
    $this->treasurer = userWithRole('treasurer');
    $this->director = userWithRole('executive_director');
    $this->deputy = userWithRole('deputy_executive_director');
    $this->service = app(DisbursementService::class);
});

function anOrderOf(int $amount)
{
    $line = test()->service->confirm(publishedCase(test()->region), $amount, test()->officer);
    $order = test()->service->gather([$line], test()->treasurer);
    test()->service->submit($order);

    return $order->refresh();
}

function theCeilingIs(int $amount): void
{
    Setting::put('approval_ceiling', $amount);
    Setting::forgetLoaded();
}

it('needs one signature while the association has set no ceiling', function () {
    // Zero is the default, and zero means the path behaves exactly as it did
    // before this task: we do not get to decide what counts as large here.
    expect(DisbursementService::approvalCeiling())->toBe(0);

    $order = anOrderOf(15_000);

    $this->service->approve($order, $this->director);

    expect($order->refresh()->status)->toBe('approved')
        ->and($order->approved_by)->toBe($this->director->id)
        ->and($order->first_approved_at)->toBeNull();
});

it('needs one signature below the ceiling', function () {
    theCeilingIs(10_000);

    $order = anOrderOf(9_000);

    $this->service->approve($order, $this->director);

    expect($order->refresh()->status)->toBe('approved')
        ->and($order->first_approved_at)->toBeNull();
});

it('needs one signature at the ceiling exactly', function () {
    theCeilingIs(10_000);

    // «فوق السقف», not «at it». A figure the association typed is a figure
    // they meant to be allowed.
    $order = anOrderOf(10_000);

    $this->service->approve($order, $this->director);

    expect($order->refresh()->status)->toBe('approved');
});

it('holds a large order on the first signature', function () {
    theCeilingIs(10_000);

    $order = anOrderOf(15_000);
    $line = $order->disbursements()->first();

    $this->service->approve($order, $this->director);
    $order->refresh();

    // Nothing downstream sees a half-approved order: the order has not moved,
    // the line has not moved, and the treasurer has not been told.
    expect($order->status)->toBe('pending_approval')
        ->and($order->approved_at)->toBeNull()
        ->and($order->first_approved_by)->toBe($this->director->id)
        ->and($order->first_approved_at)->not->toBeNull()
        ->and($line->refresh()->status)->toBe('in_order');
});

it('tells the other approvers that a second signature is wanted', function () {
    theCeilingIs(10_000);

    $this->service->approve(anOrderOf(15_000), $this->director);

    expect(AppNotification::where('template_key', 'disbursement_order_needs_second')->exists())
        ->toBeTrue();
});

it('completes on the second signature, from a different person', function () {
    theCeilingIs(10_000);

    $order = anOrderOf(15_000);
    $line = $order->disbursements()->first();

    $this->service->approve($order, $this->director);
    $this->service->approve($order->refresh(), $this->deputy);
    $order->refresh();

    expect($order->status)->toBe('approved')
        ->and($order->approved_by)->toBe($this->deputy->id)
        ->and($order->first_approved_by)->toBe($this->director->id)
        ->and($order->approved_duly)->toBeTrue()
        ->and($line->refresh()->status)->toBe('approved');
});

it('refuses the same hand twice', function () {
    theCeilingIs(10_000);

    $order = anOrderOf(15_000);

    $this->service->approve($order, $this->director);

    // Without this a ceiling is a button pressed twice.
    expect(fn () => $this->service->approve($order->refresh(), $this->director))
        ->toThrow(RuntimeException::class, __('sanabel.disbursement.needs_another_signature'));

    expect($order->refresh()->status)->toBe('pending_approval');
});

it('still refuses the hand that raised the order', function () {
    theCeilingIs(10_000);

    $order = anOrderOf(15_000);

    // The rule this path was built on, one step along and unchanged.
    expect(fn () => $this->service->approve($order, $this->treasurer))
        ->toThrow(RuntimeException::class);
});

it('keeps needing two once the first signature is on it', function () {
    theCeilingIs(10_000);

    $order = anOrderOf(15_000);
    $this->service->approve($order, $this->director);

    // Raising the ceiling afterwards does not turn one signature into an
    // approval. What the order needed, it needed.
    theCeilingIs(1_000_000);

    expect($order->refresh()->status)->toBe('pending_approval');

    $this->service->approve($order->refresh(), $this->deputy);

    expect($order->refresh()->status)->toBe('approved');
});

it('counts the whole order, not one line of it', function () {
    theCeilingIs(10_000);

    $first = $this->service->confirm(publishedCase($this->region), 6_000, $this->officer);
    $second = $this->service->confirm(publishedCase($this->region), 6_000, $this->officer);

    $order = $this->service->gather([$first, $second], $this->treasurer);
    $this->service->submit($order);

    // Two lines nobody would look at twice, and a transfer of twelve
    // thousand — which is over the ceiling.
    $this->service->approve($order->refresh(), $this->director);

    expect($order->refresh()->status)->toBe('pending_approval');
});
