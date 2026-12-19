<?php

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\ComplaintResource\Pages\EditComplaint;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\CorrectiveAction;
use App\Models\Delegation;
use App\Models\Media;
use App\Models\Setting;
use App\Services\AnonymiseService;
use App\Services\ComplaintService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

/*
 | T-429 — the history is read back from the log, so a family's complaint
 | cleared by an anonymisation showed its answer and its appeal again on the
 | ticket's own screen.
 */
it('shows nothing of an anonymised family\'s complaint in its decision history', function () {
    $region = regionWithRates();
    $case = publishedCase($region);
    $account = userWithRole('beneficiary', ['region_id' => $region->id]);
    $case->forceFill(['user_id' => $account->id])->save();

    $this->actingAs($account);
    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'لم يصل التحويل',
        'body_ar' => 'نص شكوى العائلة.',
        'category' => 'payment',
    ], actor: $account);

    $this->actingAs($this->first);
    $ticket->forceFill(['owner_id' => $this->first->id, 'status' => 'resolved', 'resolution_ar' => 'جواب يذكر بيت العائلة'])->save();
    CorrectiveAction::create([
        'complaint_id' => $ticket->id,
        'description_ar' => 'زيارة بيت العائلة في الحي',
        'owner_id' => $this->second->id,
        'due_on' => now()->addWeek()->toDateString(),
    ]);

    $this->actingAs($account);
    app(ComplaintService::class)->appeal($ticket->refresh(), 'استئناف يذكر اسم العائلة');

    Setting::put('anonymise_after_years', 0);
    $anonymise = app(AnonymiseService::class);
    $anonymise->request($case->fresh(), userWithRole('board_director', ['region_id' => $region->id]), 'سند قانوني');
    $anonymise->execute($case->fresh(), userWithRole('executive_director', ['region_id' => $region->id]));

    $texts = ['جواب يذكر بيت العائلة', 'استئناف يذكر اسم العائلة', 'نص شكوى العائلة.', 'لم يصل التحويل'];

    $this->actingAs($this->second);

    $screen = Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])->assertSuccessful();

    foreach ($texts as $text) {
        $screen->assertDontSee($text);
    }

    $log = AuditLog::whereIn('entity_type', [Complaint::class, CorrectiveAction::class])->get()
        ->map(fn (AuditLog $row) => json_encode([$row->before_json, $row->after_json], JSON_UNESCAPED_UNICODE))
        ->implode(' ');

    foreach ($texts as $text) {
        expect($log)->not->toContain($text);
    }

    expect($ticket->correctiveActions()->sole()->description_ar)->toBe(__('sanabel.anonymise.marker'));
});

/*
 | T-429 — «حماية هوية المبلغ». A signed-in reporter is the actor on their own
 | ticket's filing and appeal, and submitted_by names them in the payload; the
 | council reads the log and may not act on a ticket.
 */
it('names no signed-in reporter in the log to a reader who may not act on the ticket', function () {
    $donor = userWithRole('donor', ['name' => 'متبرع باسمه']);

    $this->actingAs($donor);
    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'شكوى متبرع',
        'body_ar' => 'نص.',
        'category' => 'service',
    ], actor: $donor);

    $created = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $ticket->id)
        ->where('action', 'created')->sole();

    expect($created->actor_id)->toBe($donor->id)
        ->and($created->after_json['submitted_by'])->toBe($donor->id);

    $council = userWithRole('council');
    $this->actingAs($council);

    $hidden = __('sanabel.audit.reporter_hidden');

    Livewire::test(ListAuditLogs::class)
        ->assertTableColumnStateSet('actor.name', $hidden, $created)
        ->assertTableColumnStateNotSet('actor.name', $donor->name, $created);

    $shown = AuditLogResource::shownPayload($created, $created->after_json);

    expect($shown['submitted_by'])->toBe($hidden)
        ->and($shown['created_by'])->toBe($hidden);

    $csv = base64_decode(Livewire::test(ListAuditLogs::class)
        ->filterTable('request_id', ['request_id' => $created->request_id])
        ->callAction('export')
        ->assertFileDownloaded()
        ->effects['download']['content']);

    $handle = fopen('php://temp', 'r+');
    fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
    rewind($handle);
    $keys = array_flip(__('sanabel.audit.csv_columns'));
    $header = array_map(fn ($h) => $keys[$h] ?? $h, fgetcsv($handle, null, ',', '"', ''));
    $rows = [];
    while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
        if ($cells !== [null]) {
            $rows[] = array_combine($header, $cells);
        }
    }

    // Only the ticket's own rows: in a test every row shares one request id.
    $mine = collect($rows)->where('entity_type', Complaint::class)->where('entity_id', (string) $ticket->id);

    expect($mine)->not->toBeEmpty();

    foreach ($mine as $row) {
        $after = json_decode($row['after_json'], true);

        expect($row['actor_id'])->toBe('')
            ->and($row['actor_name'])->toBe($hidden)
            ->and(implode(',', $row))->not->toContain($donor->name)
            ->and($after['submitted_by'] ?? null)->not->toBe($donor->id)
            ->and($after['created_by'] ?? null)->not->toBe($donor->id);
    }

    // The desk that acts on the ticket still sees who filed it.
    $this->actingAs($this->first);

    expect(AuditLogResource::shownActor($created))->toBe($donor->name)
        ->and(AuditLogResource::shownPayload($created, $created->after_json)['submitted_by'])->toBe($donor->id);
});

/** T-429, second round — a donor's ticket with its attachment, and the audit rows it wrote. */
function donorTicketWithAttachment(string $category = 'service'): array
{
    Storage::fake('media_local');

    $donor = userWithRole('donor', ['name' => 'متبرع باسمه']);

    test()->actingAs($donor);
    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'شكوى متبرع',
        'body_ar' => 'نص.',
        'category' => $category,
    ], UploadedFile::fake()->image('receipt.jpg', 600, 600), $donor);

    $created = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $ticket->id)
        ->where('action', 'created')->sole();
    $attached = AuditLog::where('entity_type', Media::class)->where('entity_id', $ticket->attachment_media_id)
        ->where('action', 'created')->sole();

    auth()->logout();

    return [$donor, $ticket, $created, $attached];
}

/** @return array<int, array<string, string>> the extract's rows, keyed by column. */
function auditExtractRows(string $requestId): array
{
    $csv = base64_decode(Livewire::test(ListAuditLogs::class)
        ->filterTable('request_id', ['request_id' => $requestId])
        ->callAction('export')
        ->assertFileDownloaded()
        ->effects['download']['content']);

    $handle = fopen('php://temp', 'r+');
    fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
    rewind($handle);
    $keys = array_flip(__('sanabel.audit.csv_columns'));
    $header = array_map(fn ($h) => $keys[$h] ?? $h, fgetcsv($handle, null, ',', '"', ''));
    $rows = [];

    while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
        if ($cells !== [null]) {
            $rows[] = array_combine($header, $cells);
        }
    }

    return $rows;
}

it('names no reporter on their attachment\'s row to a reader who may not act on the ticket', function () {
    [$donor, $ticket, , $attached] = donorTicketWithAttachment();

    expect($attached->actor_id)->toBe($donor->id);

    $hidden = __('sanabel.audit.reporter_hidden');

    $this->actingAs(userWithRole('council'));

    Livewire::test(ListAuditLogs::class)
        ->assertTableColumnStateSet('actor.name', $hidden, $attached)
        ->assertTableColumnStateNotSet('actor.name', $donor->name, $attached);

    $shown = AuditLogResource::shownPayload($attached, $attached->after_json);

    expect($shown['uploaded_by'])->toBe($hidden)
        ->and($shown['created_by'] ?? $hidden)->toBe($hidden);

    // The desk that acts on the ticket still sees who attached it.
    $this->actingAs($this->first);

    expect(AuditLogResource::shownActor($attached))->toBe($donor->name);
});

it('brings back none of a ticket\'s rows when a reader who does not handle complaints asks after a person', function () {
    [$donor, , $created, $attached] = donorTicketWithAttachment();

    $this->actingAs(userWithRole('council'));

    Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords([$created, $attached])
        ->filterTable('actor_id', $donor->id)
        ->assertCanNotSeeTableRecords([$created, $attached]);

    Livewire::test(ListAuditLogs::class)
        ->searchTable($donor->name)
        ->assertCanNotSeeTableRecords([$created, $attached]);

    // A reader of the log who handles complaints may still ask.
    grantPermission($this->first, 'manage_users');
    $this->actingAs($this->first->fresh());

    Livewire::test(ListAuditLogs::class)
        ->filterTable('actor_id', $donor->id)
        ->assertCanSeeTableRecords([$created, $attached]);
});

it('leaves out the address and browser of a hidden ticket\'s rows from the extract', function () {
    [, $ticket, $created, $attached] = donorTicketWithAttachment();

    expect($created->ip)->not->toBeEmpty()
        ->and($created->user_agent)->not->toBeEmpty();

    $this->actingAs(userWithRole('council'));

    $rows = collect(auditExtractRows($created->request_id))->filter(fn (array $row) => ($row['entity_type'] === Complaint::class && $row['entity_id'] === (string) $ticket->id)
        || ($row['entity_type'] === Media::class && $row['entity_id'] === (string) $attached->entity_id));

    expect($rows->pluck('entity_type')->unique()->sort()->values()->all())->toBe([Complaint::class, Media::class]);

    foreach ($rows as $row) {
        expect($row['ip'])->toBe('')
            ->and($row['user_agent'])->toBe('');
    }
});

it('asks once on a page whether a ticket\'s rows are hidden', function () {
    [, , $created] = donorTicketWithAttachment();

    $this->actingAs(userWithRole('council'));

    expect(AuditLogResource::hidesReporter($created))->toBeTrue();

    DB::enableQueryLog();
    DB::flushQueryLog();

    expect(AuditLogResource::hidesReporter($created))->toBeTrue()
        ->and(AuditLogResource::hidesReporter($created))->toBeTrue()
        ->and(DB::getQueryLog())->toBeEmpty();
});

it('reads a redacted text in the decision history in words, not as the stored marker', function () {
    $ticket = recordedTicket();

    $this->actingAs($this->first);
    $ticket->forceFill(['owner_id' => $this->first->id, 'status' => 'resolved', 'resolution_ar' => 'جواب سيُطمس'])->save();

    // What an erasure leaves in the log (AnonymiseService::redactPayload).
    $row = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $ticket->id)
        ->where('action', 'updated')->latest('id')->first();
    DB::table('audit_log')->where('id', $row->id)
        ->update(['after_json' => json_encode(array_merge($row->after_json, ['resolution_ar' => '[redacted]']), JSON_UNESCAPED_UNICODE)]);

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->assertSuccessful()
        ->assertSee(__('sanabel.complaint.text_redacted'))
        ->assertDontSee('[redacted]');
});

/*
 | T-429, third round — the question about a person is closed on the same
 | answer the masked cell gives (ComplaintPolicy::update): a read-only role
 | holding the complaints key in the matrix still may not act on a ticket.
 */
it('brings back none of a ticket\'s rows to a read-only reader granted the complaints key', function () {
    [$donor, , $created, $attached] = donorTicketWithAttachment();

    $council = userWithRole('council');
    grantPermission($council, 'handle_complaint');
    $this->actingAs($council->fresh());

    expect(AuditLogResource::hidesReporter($created))->toBeTrue();

    Livewire::test(ListAuditLogs::class)
        ->filterTable('actor_id', $donor->id)
        ->assertCanNotSeeTableRecords([$created, $attached]);
});

/*
 | T-429 — a desk that handles complaints but not confidential ones sees the
 | reporter of a confidential ticket masked; asking the log after that person
 | must not bring the ticket back either.
 */
it('brings back no confidential ticket\'s rows to a desk that may not handle confidential complaints', function () {
    [$donor, $ticket, $created, $attached] = donorTicketWithAttachment(Complaint::CONFIDENTIAL_CATEGORY);

    expect($ticket->is_confidential)->toBeTrue();

    // T-499 — the reading key is the confidential desk's alone
    // (PermissionService::ONLY_HELD_BY), so the chairman's deputy stands in,
    // under a delegation narrowed to these keys (ONLY_BY_DELEGATION).
    $chairman = userWithRole('board_director');
    $desk = userWithRole('deputy_board_director');
    $delegate = function (array $keys) use ($chairman, $desk) {
        Delegation::create([
            'user_id' => $desk->id, 'granted_by' => $chairman->id, 'permission_keys' => $keys,
            'reason_ar' => 'سفر رئيس مجلس الأمناء', 'starts_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
    };
    $delegate(['manage_users', 'handle_complaint', 'read_confidential_complaint']);
    $this->actingAs($desk->fresh());

    expect(AuditLogResource::hidesReporter($created))->toBeTrue();

    Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords([$created, $attached])
        ->filterTable('actor_id', $donor->id)
        ->assertCanNotSeeTableRecords([$created, $attached]);

    // The desk that may handle it still may ask.
    $delegate(['handle_confidential_complaint']);
    $this->actingAs($desk->fresh());

    Livewire::test(ListAuditLogs::class)
        ->filterTable('actor_id', $donor->id)
        ->assertCanSeeTableRecords([$created, $attached]);
});
