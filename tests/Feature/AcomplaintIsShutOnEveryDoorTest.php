<?php

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\ComplaintResource\Pages\CreateComplaint;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Setting;
use App\Services\ComplaintEscalation;
use App\Services\ComplaintService;
use Livewire\Livewire;

/*
 | T-422 — what a second look at T-416 and T-417 found: the walls they built
 | around a complaint stood on the complaints screen, and a ticket could still
 | be reached through the doors beside it.
 */

beforeEach(function () {
    seedCore();
    Setting::updateOrCreate(['key' => 'weekend_days'], ['value_json' => []]);
});

function ticket(array $attributes = []): Complaint
{
    return app(ComplaintService::class)->file(array_merge([
        'subject_ar' => 'شكوى',
        'body_ar' => 'نص الشكوى.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ], $attributes));
}

it('refuses the subject as owner when the id arrives as text', function () {
    $subject = userWithRole('executive_director');
    $t = ticket();
    $t->forceFill(['against_user_id' => $subject->id])->save();

    // What a form posts: the number as a string.
    expect(fn () => $t->forceFill(['owner_id' => (string) $subject->id])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.owner_conflict'));
});

it('does not wake the subject of a late ticket even when it sits with them', function () {
    $subject = userWithRole('executive_director');
    $colleague = userWithRole('deputy_executive_director');

    $t = ticket();
    // A row from before rule 14 was enforced on every path.
    $t->forceFill([
        'against_user_id' => $subject->id,
        'owner_id' => $subject->id,
        'created_at' => now()->subDays(30),
    ])->saveQuietly();

    expect(app(ComplaintEscalation::class)->run())->toBe(1);

    expect(AppNotification::where('recipient_id', $subject->id)->count())->toBe(0)
        ->and(AppNotification::where('recipient_id', $colleague->id)->count())->toBeGreaterThan(0);

    // The audit row counts the people actually told.
    $row = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $t->id)
        ->where('action', 'complaint_overdue')->latest('id')->first();
    expect($row?->after_json['alerted'] ?? null)->toBe(0)
        ->and($row?->after_json['escalated'] ?? null)->not->toBeNull();
});

it('lets someone who only files complaints open only their own', function () {
    $delegate = userWithRole('delegate');
    $theirs = ticket();
    $theirs->forceFill(['created_by' => $delegate->id])->saveQuietly();
    $someoneElses = ticket(['reporter_phone' => '0912345679']);

    expect($delegate->can('view', $theirs->fresh()))->toBeTrue()
        ->and($delegate->can('view', $someoneElses))->toBeFalse();
});

it('files a confidential report without letting a desk without the key decide it', function () {
    $desk = userWithRole('case_officer');
    grantPermission($desk, 'handle_complaint');
    // T-499 — the owner list of a confidential report offers its own desk only.
    $other = userWithRole('oversight_director');

    $this->actingAs($desk);

    Livewire::test(CreateComplaint::class)
        ->fillForm([
            'subject_ar' => 'بلاغ',
            'category' => Complaint::CONFIDENTIAL_CATEGORY,
            'body_ar' => 'نص البلاغ.',
            'owner_id' => $other->id,
            'status' => 'closed',
            'resolution_ar' => 'أغلق.',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $filed = Complaint::where('subject_ar', 'بلاغ')->sole();

    expect($filed->is_confidential)->toBeTrue()
        ->and($filed->status)->toBe('new')
        ->and($filed->owner_id)->toBeNull()
        ->and($filed->resolution_ar)->toBeNull();
});

it('keeps a confidential report out of the audit screen of a reader without its key', function () {
    $confidential = ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);
    $ordinary = ticket(['reporter_phone' => '0912345679']);

    $council = userWithRole('council');
    expect($council->can_('read_confidential_complaint'))->toBeFalse();

    $this->actingAs($council);
    $seen = AuditLogResource::getEloquentQuery()->where('entity_type', Complaint::class)->pluck('entity_id')->all();

    expect($seen)->not->toContain($confidential->id)
        ->and($seen)->toContain($ordinary->id);
});

it('shows the confidential report in the log to an overseer who holds the key', function () {
    $confidential = ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);

    $overseer = userWithRole('oversight_director');
    expect($overseer->can_('read_confidential_complaint'))->toBeTrue();

    $this->actingAs($overseer);

    expect(AuditLogResource::getEloquentQuery()->where('entity_type', Complaint::class)->pluck('entity_id')->all())
        ->toContain($confidential->id);
});

it('keeps a complaint out of the audit screen of the person it is about', function () {
    $council = userWithRole('council');
    $t = ticket();
    $t->forceFill(['against_user_id' => $council->id])->save();

    $this->actingAs($council);

    expect(AuditLogResource::getEloquentQuery()->where('entity_type', Complaint::class)->pluck('entity_id')->all())
        ->not->toContain($t->id);

    // Everything else in the log is where it was.
    expect(AuditLogResource::getEloquentQuery()->where('entity_type', '<>', Complaint::class)->count())
        ->toBe(AuditLog::where('entity_type', '<>', Complaint::class)->count());
});
