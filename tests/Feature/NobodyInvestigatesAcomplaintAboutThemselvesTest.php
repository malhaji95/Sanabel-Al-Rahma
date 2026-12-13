<?php

use App\Filament\Resources\ComplaintResource;
use App\Models\AppNotification;
use App\Models\Complaint;
use App\Models\Setting;
use App\Services\ComplaintEscalation;
use App\Services\ComplaintService;

/*
 | T-416 — «لا يحقق الشخص في شكوى عليه», the acceptance line of the phase-two
 | complaints item, found unmet by the audit of 13 December.
 |
 | The model already refused to make a ticket's subject its owner. But every
 | holder of `handle_complaint` listed every ticket, and the policy asked for
 | nothing more, so the person complained about could open the ticket, read
 | what was said of them, and change its status and its answer. And when it
 | ran late, the escalation woke them along with the rest of the desk.
 */

beforeEach(function () {
    seedCore();

    // Both directors hold handle_complaint and both sit on the escalation desk.
    $this->subject = userWithRole('executive_director');
    $this->colleague = userWithRole('deputy_executive_director');

    Setting::updateOrCreate(['key' => 'weekend_days'], ['value_json' => []]);

    $this->ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'تجاوز في التعامل',
        'body_ar' => 'نص الشكوى.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ]);

    $this->ticket->forceFill(['against_user_id' => $this->subject->id])->save();
});

it('keeps a complaint out of the list of the person it is about', function () {
    $this->actingAs($this->subject);
    expect(ComplaintResource::getEloquentQuery()->pluck('id')->all())->not->toContain($this->ticket->id);

    // The rest of the desk still has it.
    $this->actingAs($this->colleague);
    expect(ComplaintResource::getEloquentQuery()->pluck('id')->all())->toContain($this->ticket->id);
});

it('lets the person it is about neither read nor act on it', function () {
    expect($this->subject->can('view', $this->ticket))->toBeFalse()
        ->and($this->subject->can('update', $this->ticket))->toBeFalse()
        ->and($this->subject->can('delete', $this->ticket))->toBeFalse();

    expect($this->colleague->can('view', $this->ticket))->toBeTrue()
        ->and($this->colleague->can('update', $this->ticket))->toBeTrue();
});

it('refuses the ticket page itself to the person it is about', function () {
    $this->actingAs($this->subject)
        ->get(ComplaintResource::getUrl('edit', ['record' => $this->ticket]))
        ->assertNotFound();
});

it('leaves every other complaint where it was for that person', function () {
    $other = app(ComplaintService::class)->file([
        'subject_ar' => 'تأخر',
        'body_ar' => 'نص.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345679',
        'reporter_role' => 'visitor',
    ]);

    $this->actingAs($this->subject);

    expect(ComplaintResource::getEloquentQuery()->pluck('id')->all())->toContain($other->id)
        ->and($this->subject->can('update', $other))->toBeTrue();
});

it('does not wake the person a late complaint is about', function () {
    $this->ticket->forceFill(['created_at' => now()->subDays(30)])->saveQuietly();

    expect(app(ComplaintEscalation::class)->run())->toBe(1);

    expect(AppNotification::where('recipient_id', $this->subject->id)->count())->toBe(0)
        // One row per channel the notice goes out on, so «some», not «one».
        ->and(AppNotification::where('recipient_id', $this->colleague->id)
            ->where('template_key', 'complaint_escalated')->count())->toBeGreaterThan(0);
});
