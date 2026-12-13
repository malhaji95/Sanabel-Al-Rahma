<?php

use App\Models\Complaint;
use App\Models\Setting;
use App\Services\ComplaintEscalation;
use App\Services\ComplaintService;

/*
 | T-421 — the escalation and the appeal did not know about each other (the
 | phase-two audit, 13 December):
 |
 |   · an appeal sent the ticket back to «new» and left `alerted_at` set, and
 |     the escalation skips anything already chased — so an appealed ticket
 |     that had been chased once was never chased again;
 |   · and the window was measured from the day the complaint was first
 |     filed, so an appeal on an old ticket was overdue the moment it was
 |     lodged.
 */

beforeEach(function () {
    seedCore();
    Setting::updateOrCreate(['key' => 'weekend_days'], ['value_json' => []]);
    userWithRole('executive_director');

    $this->ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'لم يصلني ردّ',
        'body_ar' => 'نص.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ]);

    // Filed a month ago, chased once, then answered.
    $this->ticket->forceFill([
        'created_at' => now()->subDays(30),
        'alerted_at' => now()->subDays(20),
        'status' => 'resolved',
        'resolution_ar' => 'تم الرد.',
    ])->saveQuietly();
});

it('starts the clock again when the ticket is appealed', function () {
    $appealed = app(ComplaintService::class)->appeal($this->ticket->fresh(), 'لم يُنصفني الرد.');

    expect($appealed->alerted_at)->toBeNull();
});

it('does not call a fresh appeal overdue because the first complaint was old', function () {
    // Never chased, so only the window decides: the first complaint is a
    // month old, the appeal is a minute old.
    $this->ticket->forceFill(['alerted_at' => null])->saveQuietly();

    app(ComplaintService::class)->appeal($this->ticket->fresh(), 'لم يُنصفني الرد.');

    expect(app(ComplaintEscalation::class)->overdue()->pluck('id')->all())
        ->not->toContain($this->ticket->id);
});

it('chases an appeal that has itself sat too long', function () {
    app(ComplaintService::class)->appeal($this->ticket->fresh(), 'لم يُنصفني الرد.');

    $this->travel(30)->days();

    expect(app(ComplaintEscalation::class)->overdue()->pluck('id')->all())
        ->toContain($this->ticket->id);
});
