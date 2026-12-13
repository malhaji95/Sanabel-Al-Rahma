<?php

use App\Filament\Resources\ComplaintResource\Pages\EditComplaint;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Services\ComplaintService;
use Livewire\Livewire;

/*
 | T-427 — phase two, item 3, its acceptance line: «لا يحقق الشخص في شكوى
 | عليه؛ كل قرار واستئناف موثق», and «حماية هوية المبلغ عند اللزوم».
 |
 | Every save of a ticket was already in the append-only audit log, with who
 | and when. But the ticket showed only its latest answer — an appeal and a
 | second answer overwrote the first, and the desk reading the ticket could
 | not see what had been decided before, by whom, or what was appealed. And
 | the log itself carried the reporter's name and address to every reader.
 */

beforeEach(function () {
    seedCore();
    $this->first = userWithRole('executive_director');
    $this->second = userWithRole('deputy_executive_director');
});

function recordedTicket(array $overrides = []): Complaint
{
    return app(ComplaintService::class)->file(array_merge([
        'subject_ar' => 'لم تصل المساعدة',
        'body_ar' => 'نص.',
        'category' => 'payment',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ], $overrides));
}

it('keeps each decision, who took it and when, and the appeal between them', function () {
    $ticket = recordedTicket();

    $this->actingAs($this->first);
    $ticket->forceFill(['owner_id' => $this->first->id, 'status' => 'in_progress'])->save();
    $ticket->forceFill(['status' => 'resolved', 'resolution_ar' => 'جواب أول'])->save();

    auth()->logout();
    app(ComplaintService::class)->appeal($ticket->refresh(), 'لم يصلني شيء بعد الجواب.');

    $this->actingAs($this->second);
    $ticket->refresh()->forceFill(['owner_id' => $this->second->id, 'status' => 'in_progress'])->save();
    $ticket->forceFill(['status' => 'resolved', 'resolution_ar' => 'جواب ثان'])->save();

    $history = $ticket->refresh()->decisionHistory();

    expect($history->pluck('kind')->all())->toBe(['decision', 'appeal', 'decision'])
        ->and($history->pluck('actor')->all())->toBe([$this->first->name, null, $this->second->name])
        ->and($history->pluck('text')->all())->toBe(['جواب أول', 'لم يصلني شيء بعد الجواب.', 'جواب ثان'])
        ->and($history->every(fn (array $entry) => $entry['at'] !== null))->toBeTrue()
        // The ticket itself holds only the last word; the history holds them all.
        ->and($ticket->resolution_ar)->toBe('جواب ثان');
});

it('carries an answer written earlier into the decision that settles on it', function () {
    $ticket = recordedTicket();

    $this->actingAs($this->first);
    $ticket->forceFill(['owner_id' => $this->first->id, 'status' => 'in_progress', 'resolution_ar' => 'نصّ كُتب قبل الحسم'])->save();
    $ticket->forceFill(['status' => 'resolved'])->save();

    expect($ticket->decisionHistory()->pluck('text')->all())->toBe(['نصّ كُتب قبل الحسم']);
});

it('keeps a change to a settled answer as its own entry', function () {
    $ticket = recordedTicket();

    $this->actingAs($this->first);
    $ticket->forceFill(['owner_id' => $this->first->id, 'status' => 'resolved', 'resolution_ar' => 'الأول'])->save();
    $ticket->forceFill(['resolution_ar' => 'بعد التصحيح'])->save();

    $history = $ticket->decisionHistory();

    expect($history)->toHaveCount(2)
        ->and($history->pluck('text')->all())->toBe(['الأول', 'بعد التصحيح']);
});

it('shows the history on the ticket to the desk that acts on it', function () {
    $ticket = recordedTicket();

    $this->actingAs($this->first);
    $ticket->forceFill(['owner_id' => $this->first->id, 'status' => 'resolved', 'resolution_ar' => 'جواب أول'])->save();

    auth()->logout();
    app(ComplaintService::class)->appeal($ticket->refresh(), 'سبب الاستئناف المكتوب');

    $this->actingAs($this->second);

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->assertSuccessful()
        ->assertSee(__('sanabel.complaint.decisions'))
        ->assertSee('جواب أول')
        ->assertSee('سبب الاستئناف المكتوب')
        ->assertSee(__('sanabel.complaint.by_reporter'));
});

it('keeps the reporter\'s name and address out of the log', function () {
    $ticket = recordedTicket(['reporter_name_ar' => 'زائر مجهول', 'reporter_email' => 'visitor@example.com']);

    $created = AuditLog::where('entity_type', Complaint::class)
        ->where('entity_id', $ticket->id)
        ->where('action', 'created')
        ->sole();

    expect($created->after_json['reporter_name_ar'])->toBe('[redacted]')
        ->and($created->after_json['reporter_email'])->toBe('[redacted]')
        // The ticket itself still has them, for the desk that answers.
        ->and($ticket->reporter_name_ar)->toBe('زائر مجهول');
});
