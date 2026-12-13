<?php

use App\Models\Sponsorship;
use App\Services\SponsorshipService;

/*
 | T-419 — the phase-two audit (13 December) found the sponsorship status a
 | free select: any holder of 'donate' could set any status, so a sponsorship
 | the system had marked lapsed after three unpaid months could be clicked
 | back to active with nothing paid. «منع القفز غير المصرح بين الحالات».
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
});

function sponsorshipIn(string $status): Sponsorship
{
    $sponsorship = Sponsorship::factory()->create([
        'beneficiary_id' => familyOf(test()->region)->id,
    ]);

    // Fixtures may start anywhere; the rule is about moving.
    $sponsorship->forceFill(['status' => $status])->saveQuietly();

    return $sponsorship->fresh();
}

it('lets a lapsed sponsorship come back when the donor resumes', function () {
    $s = sponsorshipIn('lapsed');
    $s->update(['status' => 'active']);

    expect($s->fresh()->status)->toBe('active');
});

it('lets an active sponsorship complete or be cancelled', function (string $to) {
    $s = sponsorshipIn('active');
    $s->update(['status' => $to]);

    expect($s->fresh()->status)->toBe($to);
})->with(['completed', 'cancelled']);

it('never reopens a finished sponsorship', function (string $from, string $to) {
    $s = sponsorshipIn($from);

    expect(fn () => $s->update(['status' => $to]))->toThrow(RuntimeException::class);
    expect($s->fresh()->status)->toBe($from);
})->with([
    ['completed', 'active'],
    ['cancelled', 'active'],
    ['completed', 'lapsed'],
    ['cancelled', 'completed'],
]);

it('lets the system lapse an active one, as it always has', function () {
    $s = sponsorshipIn('active');

    $s->forceFill(['status' => 'lapsed'])->save();

    expect($s->fresh()->status)->toBe('lapsed');
});

it('offers on the screen only where the sponsorship may go', function () {
    expect(sponsorshipIn('completed')->reachableStatuses())->toBe(['completed'])
        ->and(sponsorshipIn('lapsed')->reachableStatuses())->toEqualCanonicalizing(['lapsed', 'active', 'completed', 'cancelled'])
        ->and(sponsorshipIn('active')->reachableStatuses())->toEqualCanonicalizing(['active', 'lapsed', 'completed', 'cancelled']);
});

it('says in Arabic which move was refused', function () {
    $s = sponsorshipIn('completed');

    expect(fn () => $s->update(['status' => 'active']))
        ->toThrow(RuntimeException::class, __('sanabel.sponsorship.transition_refused', [
            'from' => __('sanabel.sponsorship_status.completed'),
            'to' => __('sanabel.sponsorship_status.active'),
        ]));
});

/*
 | T-422 — the review of T-419 found the one move it named still open: a
 | lapsed sponsorship could be clicked back to active with the unpaid months
 | that lapsed it still unpaid, and nothing would say so until the next
 | morning's sweep lapsed it again.
 */
function unpaidMonths(Sponsorship $s, int $count): void
{
    foreach (range(1, $count) as $i) {
        $s->installments()->create([
            'period' => now()->subMonths($i)->format('Y-m'),
            'due_date' => now()->subMonths($i)->startOfMonth(),
            'amount' => 100_000,
            'status' => 'overdue',
        ]);
    }
}

it('keeps a lapsed sponsorship lapsed while what lapsed it is unpaid', function () {
    $s = sponsorshipIn('lapsed');
    unpaidMonths($s, 2);

    expect(fn () => $s->update(['status' => 'active']))
        ->toThrow(RuntimeException::class, __('sanabel.sponsorship.resume_unpaid'));

    expect($s->fresh()->status)->toBe('lapsed')
        ->and($s->fresh()->reachableStatuses())->not->toContain('active');
});

it('lets it come back once the latest month is paid', function () {
    $s = sponsorshipIn('lapsed');
    unpaidMonths($s, 2);
    $s->installments()->reorder('due_date', 'desc')->first()->forceFill(['status' => 'paid'])->save();

    $s->update(['status' => 'active']);

    expect($s->fresh()->status)->toBe('active');
});

it('starts every new sponsorship active', function () {
    expect(fn () => Sponsorship::factory()->create([
        'beneficiary_id' => familyOf(test()->region)->id,
        'status' => 'completed',
    ]))->toThrow(RuntimeException::class, __('sanabel.sponsorship.must_start_active'));
});
