<?php

use App\Filament\Resources\ComplaintResource\Pages\CreateComplaint;
use App\Models\Complaint;
use App\Models\Setting;
use App\Services\ComplaintEscalation;
use App\Services\ComplaintService;
use Livewire\Livewire;

/*
 | T-427 — phase two, item 3: «Triage، إسناد محقق مستقل، معلومات إضافية،
 | قرار، Appeal، Restricted complaints، مهلة تصعيد … وإجراءات تصحيحية.»
 |
 | Every ticket waited the same three working days before anybody was chased,
 | whether it was a family with no food this week or a suggestion for the
 | website. Triage is the desk saying which is which when the ticket comes in,
 | and the escalation window reading what it said.
 */

beforeEach(function () {
    seedCore();
    Setting::updateOrCreate(['key' => 'weekend_days'], ['value_json' => []]);
});

function intakeTicket(array $overrides = []): Complaint
{
    return app(ComplaintService::class)->file(array_merge([
        'subject_ar' => 'لم تصل المساعدة',
        'body_ar' => 'مضى أسبوع بلا شيء.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ], $overrides));
}

it('lets the desk set a priority when it files a ticket', function () {
    $this->actingAs(userWithRole('executive_director'));

    Livewire::test(CreateComplaint::class)
        ->fillForm([
            'subject_ar' => 'انقطاع المساعدة',
            'category' => 'service',
            'body_ar' => 'نص.',
            'priority' => 'urgent',
            'status' => 'new',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Complaint::where('subject_ar', 'انقطاع المساعدة')->sole()->priority)->toBe('urgent');
});

it('files a visitor\'s ticket as normal', function () {
    expect(intakeTicket()->refresh()->priority)->toBe('normal');
});

it('chases an urgent complaint on its own shorter window', function () {
    $urgent = intakeTicket();
    $urgent->forceFill(['priority' => 'urgent', 'created_at' => now()->subDays(2)])->saveQuietly();

    $normal = intakeTicket(['reporter_phone' => '0912345679']);
    $normal->forceFill(['created_at' => now()->subDays(2)])->saveQuietly();

    expect(app(ComplaintEscalation::class)->overdue()->pluck('id')->all())->toBe([$urgent->id])
        ->and(ComplaintEscalation::dueWorkingDays('urgent'))->toBe(1)
        ->and(ComplaintEscalation::dueWorkingDays('normal'))->toBe(3);
});

it('reads the urgent window from the settings', function () {
    $urgent = intakeTicket();
    $urgent->forceFill(['priority' => 'urgent', 'created_at' => now()->subDays(2)])->saveQuietly();

    Setting::updateOrCreate(['key' => 'complaint_due_working_days_urgent'], ['value_json' => 5]);

    expect(app(ComplaintEscalation::class)->overdue())->toBeEmpty();
});

it('gives a low-priority ticket the longer window', function () {
    $low = intakeTicket();
    $low->forceFill(['priority' => 'low', 'created_at' => now()->subDays(4)])->saveQuietly();

    expect(app(ComplaintEscalation::class)->overdue())->toBeEmpty();

    $low->forceFill(['created_at' => now()->subDays(6)])->saveQuietly();

    expect(app(ComplaintEscalation::class)->overdue()->pluck('id')->all())->toBe([$low->id]);
});
