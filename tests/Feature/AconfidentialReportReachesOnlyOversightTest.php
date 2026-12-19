<?php

/*
 | T-499 — the association's promise of 19 December, after a confidential
 | report on the executive director (CMP-26-00002) reached the executive
 | director, who could edit the reporter's words and re-point the ticket:
 |
 |   «البلاغ السري والملاحظة الرقابية ما بيوصلوا إلا للجنة الرقابة والتدقيق
 |    ولرئيس مجلس الأمناء، وما بيشوفهن المدير التنفيذي ولا نائبه. بنضيف خيار
 |    «الشكوى بحق» وقت تقديم الشكوى، وإذا كانت بحق المدير التنفيذي أو نائبه
 |    بتروح تلقائيا للرقابة ورئيس المجلس وما بتوصل للشخص المشكو منه أبدا.
 |    نص الشكوى يلي كتبه المشتكي ما حدا بيقدر يعدله بعد الإرسال، والمعالج
 |    بيغير الحالة ويكتب المعالجة بس، وكل شي بيتسجل بالسجل الرقابي. قائمة
 |    «المسؤول» بتقتصر على المخولين بمعالجة الشكاوى، وما بتطلع فيها
 |    المناديب. الشكوى رقم CMP-26-00002 الموجودة حاليا منحولها للرقابة بعد
 |    التحديث».
 |
 | A — who reads and handles a confidential report; B — «الشكوى بحق»;
 | C — the reporter's text is closed; D — the owner list; E — the
 | correction command; F — the review findings on T-497.
 */

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\ComplaintResource;
use App\Filament\Resources\ComplaintResource\Pages\CreateComplaint;
use App\Filament\Resources\ComplaintResource\Pages\EditComplaint;
use App\Filament\Resources\ShariaReferralResource;
use App\Livewire\ContactDesk;
use App\Livewire\DonorPortal;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\BreakGlassGrant;
use App\Models\Complaint;
use App\Models\Delegation;
use App\Models\Donor;
use App\Models\Media;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Services\ComplaintEscalation;
use App\Services\ComplaintService;
use App\Services\NotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    Setting::updateOrCreate(['key' => 'weekend_days'], ['value_json' => []]);
});

/** A ticket filed by a visitor, through the one service every door uses. */
function t499Ticket(array $overrides = [], ?UploadedFile $attachment = null): Complaint
{
    return app(ComplaintService::class)->file(array_merge([
        'subject_ar' => 'شكوى',
        'body_ar' => 'نص الشكوى كما كتبه المشتكي.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ], $overrides), $attachment);
}

/** @return list<int> the tickets this account's complaints list holds */
function t499Listed($user): array
{
    test()->actingAs($user);

    return ComplaintResource::getEloquentQuery()->pluck('id')->map(fn ($id) => (int) $id)->all();
}

function t499Desk(): array
{
    return [
        'director' => userWithRole('executive_director'),
        'deputy' => userWithRole('deputy_executive_director'),
        'officer' => userWithRole('complaints_officer'),
        'oversight' => userWithRole('oversight_director'),
        'chairman' => userWithRole('board_director'),
    ];
}

// A — who reads and handles a confidential report.

it('gives the confidential keys to the oversight committee and the chairman, and takes them from both directors', function () {
    $desk = t499Desk();

    foreach (['read_confidential_complaint', 'handle_confidential_complaint'] as $key) {
        expect($desk['oversight']->can_($key))->toBeTrue()
            ->and($desk['chairman']->can_($key))->toBeTrue()
            ->and($desk['director']->can_($key))->toBeFalse()
            ->and($desk['deputy']->can_($key))->toBeFalse()
            ->and($desk['officer']->can_($key))->toBeFalse()
            ->and(userWithRole('deputy_board_director')->can_($key))->toBeFalse();
    }

    // The committee's one write: everything else stays refused to it.
    expect($desk['oversight']->isReadOnly())->toBeTrue()
        ->and($desk['oversight']->can_('handle_complaint'))->toBeFalse()
        ->and($desk['oversight']->can_('approve_case'))->toBeFalse();

    // Neither a matrix edit nor a break-glass grant hands them back to the director.
    grantPermission($desk['director'], 'read_confidential_complaint');
    expect(fn () => BreakGlassGrant::create([
        'user_id' => $desk['director']->id, 'permission_key' => 'handle_confidential_complaint',
        'granted_by' => $desk['chairman']->id, 'reason_ar' => 'تجربة',
        'starts_at' => now(), 'expires_at' => now()->addHours(2),
    ]))->toThrow(RuntimeException::class, __('sanabel.break_glass.outside_role_ceiling'));
    $director = $desk['director']->fresh();

    expect($director->can_('read_confidential_complaint'))->toBeFalse()
        ->and($director->can_('handle_confidential_complaint'))->toBeFalse();
});

it('lets the chairman’s deputy read and handle them only under a delegation', function () {
    $desk = t499Desk();
    $report = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);
    $deputyChairman = userWithRole('deputy_board_director');

    expect($deputyChairman->can('view', $report))->toBeFalse();

    // Not by a matrix edit of his own row, nor by a break-glass grant.
    grantPermission($deputyChairman, 'read_confidential_complaint');
    grantPermission($deputyChairman, 'handle_confidential_complaint');
    expect(fn () => BreakGlassGrant::create([
        'user_id' => $deputyChairman->id, 'permission_key' => 'read_confidential_complaint',
        'granted_by' => $desk['chairman']->id, 'reason_ar' => 'تجربة',
        'starts_at' => now(), 'expires_at' => now()->addHours(2),
    ]))->toThrow(RuntimeException::class, __('sanabel.break_glass.outside_role_ceiling'));
    $deputyChairman = $deputyChairman->fresh();

    expect($deputyChairman->can_('read_confidential_complaint'))->toBeFalse()
        ->and($deputyChairman->can('view', $report))->toBeFalse()
        ->and(app(ComplaintService::class)->handlersOf($report)->modelKeys())->not->toContain($deputyChairman->id);

    Delegation::create([
        'user_id' => $deputyChairman->id, 'granted_by' => $desk['chairman']->id, 'permission_keys' => null,
        'reason_ar' => 'سفر رئيس مجلس الأمناء', 'starts_at' => now(), 'expires_at' => now()->addDays(7),
    ]);
    $deputyChairman->forgetGrants();

    expect($deputyChairman->can('view', $report))->toBeTrue()
        ->and($deputyChairman->can('update', $report))->toBeTrue()
        // And he is on the owner list while the delegation is open.
        ->and(app(ComplaintService::class)->handlersOf($report)->modelKeys())->toContain($deputyChairman->id);
});

it('keeps a confidential report from both directors and the complaints officer on every path, and opens it to oversight and the chairman', function () {
    $desk = t499Desk();
    $report = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);

    foreach (['director', 'deputy', 'officer'] as $who) {
        $user = $desk[$who];

        expect(t499Listed($user))->not->toContain($report->id)
            ->and($user->can('view', $report))->toBeFalse()
            ->and($user->can('update', $report))->toBeFalse()
            // What the edit page resolves its record through: nothing, so 404.
            ->and(ComplaintResource::resolveRecordRouteBinding($report->getRouteKey()))->toBeNull();
    }

    foreach (['oversight', 'chairman'] as $who) {
        $user = $desk[$who];

        expect(t499Listed($user))->toContain($report->id)
            ->and($user->can('view', $report))->toBeTrue()
            ->and($user->can('update', $report))->toBeTrue();
    }

    // The committee opens the list and the edit page, and handles it there.
    $this->actingAs($desk['oversight']);
    $this->get(ComplaintResource::getUrl('index'))->assertOk();

    Livewire::test(EditComplaint::class, ['record' => $report->getRouteKey()])
        ->fillForm(['status' => 'in_progress', 'owner_id' => $desk['oversight']->id, 'resolution_ar' => 'قيد التحقق'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($report->fresh()->status)->toBe('in_progress')
        ->and((int) $report->fresh()->owner_id)->toBe($desk['oversight']->id)
        // Not a ticket of the general desk: the committee does not read those.
        ->and(t499Listed($desk['oversight']))->not->toContain(t499Ticket()->id)
        // And nobody finds it through global search: the resource offers none.
        ->and(ComplaintResource::canGloballySearch())->toBeFalse();
});

it('wakes only oversight and the chairman for a late confidential report', function () {
    $desk = t499Desk();
    $report = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);

    // Held, before T-499, by the director: he is not woken as its owner either.
    $report->forceFill(['owner_id' => $desk['director']->id, 'status' => 'assigned', 'created_at' => now()->subDays(30)])->saveQuietly();

    app(ComplaintEscalation::class)->run();

    $woken = AppNotification::whereIn('template_key', ['complaint_overdue', 'complaint_escalated'])
        ->pluck('recipient_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

    expect($woken)->toBe(collect([$desk['oversight']->id, $desk['chairman']->id])->sort()->values()->all());
});

it('keeps a confidential report’s rows and its attachment’s rows out of the log for the directors', function () {
    Storage::fake(config('sanabel.media_disk'));
    $desk = t499Desk();
    $report = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY], UploadedFile::fake()->image('proof.jpg', 400, 400));

    $rows = AuditLog::where(fn ($q) => $q
        ->where(fn ($c) => $c->where('entity_type', Complaint::class)->where('entity_id', $report->id))
        ->orWhere(fn ($m) => $m->where('entity_type', Media::class)->where('entity_id', $report->attachment_media_id)))
        ->pluck('id')->all();

    expect(AuditLog::whereIn('id', $rows)->where('entity_type', Media::class)->count())->toBeGreaterThan(0);

    $seen = function ($user) {
        $this->actingAs($user);

        return AuditLogResource::getEloquentQuery()->pluck('id')->all();
    };

    foreach (['director', 'deputy', 'officer'] as $who) {
        expect(array_intersect($rows, $seen($desk[$who])))->toBe([]);
    }

    expect(array_values(array_intersect($rows, $seen($desk['oversight']))))->toEqualCanonicalizing($rows);
});

// B — «الشكوى بحق».

it('offers «الشكوى بحق» on the contact desk and stores the choice on every filing', function () {
    $component = Livewire::test(ContactDesk::class)
        ->assertSee(__('sanabel.complaint.against_office'));

    foreach (Complaint::AGAINST_OFFICES as $office) {
        $component->assertSee(__('sanabel.complaint_against.'.$office));
    }

    foreach (['name' => 'سامر', 'phone' => '0912345678', 'role' => 'visitor', 'category' => 'service',
        'subject' => 'تأخر في الرد', 'body' => 'لم يصلني أي رد منذ شهر.', 'consent' => true] as $key => $value) {
        $component->set($key, $value);
    }

    $component->call('file')->assertHasNoErrors();

    expect(Complaint::sole()->against_office)->toBe('none')
        ->and(Complaint::sole()->is_confidential)->toBeFalse();

    expect(fn () => t499Ticket(['against_office' => 'admin']))
        ->toThrow(RuntimeException::class, __('sanabel.complaints.unknown_office'));
});

it('routes a complaint against the executive director to oversight whatever kind was picked, and hides it from every holder of the office', function (int $holders) {
    $directors = collect(range(1, $holders))->map(fn () => userWithRole('executive_director'));
    $deputy = userWithRole('deputy_executive_director');
    $oversight = userWithRole('oversight_director');
    $chairman = userWithRole('board_director');

    $component = Livewire::test(ContactDesk::class);
    foreach (['name' => 'سامر', 'phone' => '0912345678', 'role' => 'visitor', 'category' => 'service',
        'against' => 'executive_director', 'subject' => 'شكوى على الإدارة', 'body' => 'نص الشكوى على المدير التنفيذي.',
        'consent' => true] as $key => $value) {
        $component->set($key, $value);
    }
    $component->call('file')->assertHasNoErrors();

    $ticket = Complaint::sole();

    expect($ticket->category)->toBe('service')
        ->and($ticket->against_office)->toBe('executive_director')
        ->and($ticket->is_confidential)->toBeTrue()
        ->and($ticket->against_user_id)->toBe($holders === 1 ? $directors->first()->id : null);

    foreach ($directors as $director) {
        expect(t499Listed($director))->not->toContain($ticket->id)
            ->and($ticket->isAbout($director))->toBeTrue()
            ->and($director->can('view', $ticket))->toBeFalse()
            ->and($director->can('update', $ticket))->toBeFalse()
            ->and(ComplaintResource::resolveRecordRouteBinding($ticket->getRouteKey()))->toBeNull();
    }

    // Nor the deputy; oversight and the chairman have it.
    expect(t499Listed($deputy))->not->toContain($ticket->id)
        ->and(t499Listed($oversight))->toContain($ticket->id)
        ->and(t499Listed($chairman))->toContain($ticket->id);

    $ticket->forceFill(['created_at' => now()->subDays(30)])->saveQuietly();
    app(ComplaintEscalation::class)->run();

    expect(AppNotification::whereIn('recipient_id', $directors->pluck('id')->push($deputy->id))->count())->toBe(0)
        ->and(AppNotification::where('recipient_id', $oversight->id)->exists())->toBeTrue();
})->with(['two active holders' => 2, 'no holder' => 0, 'one holder' => 1]);

it('hides a ticket against an office from its holders in the log and the sharia picker as well', function () {
    $directors = [userWithRole('executive_director'), userWithRole('executive_director')];
    $ticket = t499Ticket(['against_office' => 'executive_director']);

    foreach ($directors as $director) {
        $this->actingAs($director);

        expect(AuditLogResource::getEloquentQuery()->where('entity_type', Complaint::class)->where('entity_id', $ticket->id)->exists())->toBeFalse()
            ->and(ShariaReferralResource::linkOptions('complaint', null))->not->toHaveKey($ticket->id)
            ->and(Complaint::query()->notAbout($director)->whereKey($ticket->id)->exists())->toBeFalse();
    }
});

it('stores «الشكوى بحق» from the panel’s create form with a CMP reference issued by the service', function () {
    $this->actingAs(userWithRole('complaints_officer'));

    Livewire::test(CreateComplaint::class)
        ->fillForm([
            'subject_ar' => 'شكوى هاتفية',
            'category' => 'service',
            'body_ar' => 'اتصل المشتكي وأملى الشكوى.',
            'against_office' => 'deputy_executive_director',
            'priority' => 'normal',
            'status' => 'new',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $filed = Complaint::where('subject_ar', 'شكوى هاتفية')->sole();

    expect($filed->reference_no)->toMatch('/^CMP-\d{2}-\d{5}$/')
        ->and($filed->against_office)->toBe('deputy_executive_director')
        // The desk that filed it lacks the confidential keys, so it is filed, not decided.
        ->and($filed->is_confidential)->toBeTrue()
        ->and($filed->status)->toBe('new');
});

// C — the reporter's text is closed.

it('refuses every change to what the reporter wrote once the ticket is saved, and lets the handler move status, owner and priority', function () {
    $owner = userWithRole('complaints_officer');
    $ticket = t499Ticket(['reporter_email' => 'r@example.test', 'against_office' => 'staff']);

    foreach ([
        'subject_ar' => 'موضوع آخر', 'body_ar' => 'نص آخر', 'category' => 'other',
        'reporter_name_ar' => 'اسم آخر', 'reporter_email' => 'x@example.test', 'reporter_phone_encrypted' => '0999999999',
        'reporter_role' => 'donor', 'against_office' => 'none', 'attachment_media_id' => 999, 'reference_no' => 'CMP-00-00000',
    ] as $column => $value) {
        expect(fn () => Complaint::find($ticket->id)->forceFill([$column => $value])->save())
            ->toThrow(RuntimeException::class, __('sanabel.complaints.reporter_text_locked'));
    }

    $fresh = Complaint::find($ticket->id);
    $fresh->update(['priority' => 'urgent', 'owner_id' => $owner->id, 'status' => 'in_progress', 'resolution_ar' => 'قيد المعالجة']);

    expect($fresh->fresh()->subject_ar)->toBe('شكوى')
        ->and($fresh->fresh()->status)->toBe('in_progress');

    // Every change is in the log, before and after (Auditable).
    $row = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $ticket->id)->where('action', 'updated')->latest('id')->first();

    expect($row->before_json['status'])->toBe('new')
        ->and($row->after_json['status'])->toBe('in_progress')
        ->and($row->after_json['priority'])->toBe('urgent');
});

it('draws the reporter’s text disabled on the edit page, and a forged value does not reach the row', function () {
    $officer = userWithRole('complaints_officer');
    $ticket = t499Ticket(['against_office' => 'delegate']);
    $this->actingAs($officer);

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->assertFormFieldIsDisabled('subject_ar')
        ->assertFormFieldIsDisabled('body_ar')
        ->assertFormFieldIsDisabled('category')
        ->assertFormFieldIsDisabled('against_office')
        ->assertFormFieldIsDisabled('against_user_id')
        ->assertSee(__('sanabel.complaint_against.delegate'))
        ->set('data.subject_ar', 'نص مزوّر')
        ->set('data.body_ar', 'نص مزوّر')
        ->fillForm(['priority' => 'urgent'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($ticket->fresh()->subject_ar)->toBe('شكوى')
        ->and($ticket->fresh()->body_ar)->toBe('نص الشكوى كما كتبه المشتكي.')
        ->and($ticket->fresh()->priority)->toBe('urgent');
});

// D — the owner list.

it('offers as owner only those who may handle the ticket, never a delegate or the person it is about, and refuses a forged id', function () {
    $desk = t499Desk();
    $delegate = userWithRole('delegate');
    $inactive = userWithRole('complaints_officer', ['is_active' => false]);
    $service = app(ComplaintService::class);

    $ordinary = t499Ticket();
    $owners = $service->handlersOf($ordinary)->modelKeys();

    expect($owners)->toContain($desk['officer']->id, $desk['director']->id, $desk['deputy']->id)
        ->not->toContain($delegate->id, $inactive->id, $desk['oversight']->id);

    $againstDirector = t499Ticket(['against_office' => 'executive_director']);
    $owners = $service->handlersOf($againstDirector)->modelKeys();

    expect($owners)->toEqualCanonicalizing([$desk['oversight']->id, $desk['chairman']->id]);

    // The person it is about, by name.
    $ordinary->forceFill(['against_user_id' => $desk['officer']->id])->save();
    expect($service->handlersOf($ordinary->fresh())->modelKeys())->not->toContain($desk['officer']->id);

    // The server refuses a delegate's id typed into the request.
    $this->actingAs($desk['director']);

    Livewire::test(EditComplaint::class, ['record' => $ordinary->getRouteKey()])
        ->fillForm(['status' => 'assigned', 'owner_id' => $delegate->id])
        ->call('save')
        ->assertHasFormErrors(['owner_id']);

    expect($ordinary->fresh()->owner_id)->toBeNull();

    // And the model refuses a holder of the office as owner, whatever wrote it.
    expect(fn () => Complaint::find($againstDirector->id)->forceFill(['owner_id' => $desk['director']->id])->save())
        ->toThrow(RuntimeException::class, __('sanabel.complaints.owner_conflict'));
});

// E — the correction command.

it('routes an existing ticket to oversight with the correction command, once', function () {
    $desk = t499Desk();
    $ticket = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY, 'subject_ar' => 'شكوى على المدير التنفيذي']);

    // As CMP-26-00002 stood: the director held it.
    $ticket->forceFill(['owner_id' => $desk['director']->id, 'status' => 'assigned'])->saveQuietly();

    $exit = Artisan::call('sanabel:complaint-against', ['reference' => $ticket->reference_no, 'office' => 'executive_director']);
    $output = Artisan::output();

    $fresh = $ticket->fresh();

    expect($exit)->toBe(0)
        ->and($output)->toContain($ticket->reference_no)
        ->and($output)->toContain(__('sanabel.complaints.correction_owner_released'))
        ->and($output)->not->toContain($desk['director']->name)
        ->and($fresh->against_office)->toBe('executive_director')
        ->and((int) $fresh->against_user_id)->toBe($desk['director']->id)
        ->and($fresh->owner_id)->toBeNull()
        // A held ticket names its holder (T-427): released, it is new again.
        ->and($fresh->status)->toBe('new')
        ->and($output)->toContain(__('sanabel.complaints.correction_owner_released_to_new'))
        ->and($fresh->subject_ar)->toBe('شكوى على المدير التنفيذي')
        ->and($desk['director']->can('view', $fresh))->toBeFalse();

    $row = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $ticket->id)->where('action', 'updated')->latest('id')->first();

    expect($row->actor_id)->toBeNull()
        ->and($row->after_json['against_office'])->toBe('executive_director');

    // Twice is once.
    $rows = AuditLog::count();
    Artisan::call('sanabel:complaint-against', ['reference' => mb_strtolower($ticket->reference_no), 'office' => 'executive_director']);

    expect(Artisan::output())->toContain($ticket->reference_no)
        ->and(AuditLog::count())->toBe($rows);

    // Oversight takes it from there: a priority change saves.
    $this->actingAs($desk['oversight']);
    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->fillForm(['priority' => 'urgent'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($ticket->fresh()->priority)->toBe('urgent');
});

it('leaves a decided ticket with whoever decided it, unless that is the person it is about', function () {
    $desk = t499Desk();
    $service = app(ComplaintService::class);

    // Decided by the complaints officer, who may no longer handle it: kept.
    $byOfficer = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);
    $byOfficer->forceFill(['owner_id' => $desk['officer']->id, 'status' => 'resolved'])->saveQuietly();

    expect($service->releaseIfBarred($byOfficer))->toBeFalse()
        ->and((int) $byOfficer->owner_id)->toBe($desk['officer']->id)
        ->and($desk['officer']->can('view', $byOfficer->fresh()))->toBeFalse();

    // Decided by the director it turns out to be about: released, still resolved.
    $byDirector = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);
    $byDirector->forceFill(['owner_id' => $desk['director']->id, 'status' => 'resolved'])->saveQuietly();

    Artisan::call('sanabel:complaint-against', ['reference' => $byDirector->reference_no, 'office' => 'executive_director']);

    $fresh = $byDirector->fresh();

    expect($fresh->owner_id)->toBeNull()
        ->and($fresh->status)->toBe('resolved')
        ->and($fresh->against_office)->toBe('executive_director')
        ->and($desk['director']->can('view', $fresh))->toBeFalse();
});

it('routes an ordinary ticket too, and refuses an unknown office or reference', function () {
    userWithRole('executive_director');
    userWithRole('executive_director');
    $ticket = t499Ticket();

    expect(Artisan::call('sanabel:complaint-against', ['reference' => $ticket->reference_no, 'office' => 'deputy_executive_director']))->toBe(0);

    expect($ticket->fresh()->is_confidential)->toBeTrue()
        ->and($ticket->fresh()->against_office)->toBe('deputy_executive_director');

    expect(Artisan::call('sanabel:complaint-against', ['reference' => $ticket->reference_no, 'office' => 'admin']))->toBe(1)
        ->and(Artisan::call('sanabel:complaint-against', ['reference' => 'CMP-00-99999', 'office' => 'executive_director']))->toBe(1);
});

// The live database: the migration and the command that adds what is missing.

it('takes the confidential keys from the directors on a live database and never gives them back', function () {
    $keys = Permission::whereIn('key', ['read_confidential_complaint', 'handle_confidential_complaint'])->pluck('id', 'key');
    $role = fn (string $key) => Role::where('key', $key)->value('id');

    // As production stood before T-499.
    foreach (['executive_director', 'deputy_executive_director'] as $office) {
        foreach ($keys as $id) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $role($office), 'permission_id' => $id, 'scope' => 'all']);
        }
    }
    DB::table('permission_role')->where('role_id', $role('oversight_director'))->where('permission_id', $keys['handle_confidential_complaint'])->delete();

    // And a ticket whose status moved before the column existed.
    $this->travelTo(now()->setDate(2026, 12, 2)->setTime(9, 0));
    $moved = t499Ticket();
    $this->travelTo(now()->setDate(2026, 12, 5));
    $moved->update(['status' => 'in_progress', 'owner_id' => userWithRole('complaints_officer')->id]);
    $this->travelTo(now()->setDate(2026, 12, 8));
    $moved->update(['priority' => 'urgent']);
    $untouched = t499Ticket();

    // A confidential report the director held, as CMP-26-00002 stood; one the
    // committee holds; and an ordinary ticket he holds, which he still may.
    $director = userWithRole('executive_director');
    $oversight = userWithRole('oversight_director');
    $heldByDirector = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);
    $heldByDirector->forceFill(['owner_id' => $director->id, 'status' => 'assigned'])->saveQuietly();
    $heldByOversight = t499Ticket(['category' => Complaint::CONFIDENTIAL_CATEGORY]);
    $heldByOversight->forceFill(['owner_id' => $oversight->id, 'status' => 'in_progress'])->saveQuietly();
    $ordinary = t499Ticket();
    $ordinary->forceFill(['owner_id' => $director->id, 'status' => 'assigned'])->saveQuietly();

    DB::table('complaints')->update(['status_changed_at' => null]);
    $this->travelTo(now()->setDate(2026, 12, 10));

    $migration = require database_path('migrations/2026_12_19_120000_confidential_reports_reach_only_oversight_and_the_chairman.php');
    $migration->up();

    $released = $heldByDirector->fresh();

    expect($released->owner_id)->toBeNull()
        ->and($released->status)->toBe('new')
        ->and($released->status_changed_at->toDateString())->toBe('2026-12-10')
        ->and((int) $heldByOversight->fresh()->owner_id)->toBe($oversight->id)
        ->and($heldByOversight->fresh()->status)->toBe('in_progress')
        ->and((int) $ordinary->fresh()->owner_id)->toBe($director->id)
        ->and($ordinary->fresh()->status)->toBe('assigned');

    $row = AuditLog::where('entity_type', Complaint::class)->where('entity_id', $heldByDirector->id)->where('action', 'updated')->sole();

    expect($row->actor_id)->toBeNull()
        ->and((int) $row->before_json['owner_id'])->toBe($director->id)
        ->and($row->before_json['status'])->toBe('assigned')
        ->and($row->after_json['owner_id'])->toBeNull()
        ->and($row->after_json['status'])->toBe('new');

    // Run twice, the second run changes nothing.
    $rows = AuditLog::count();
    $migration->up();
    expect(AuditLog::count())->toBe($rows);

    $holders = fn (string $key) => DB::table('permission_role')->join('roles', 'roles.id', '=', 'permission_role.role_id')
        ->where('permission_id', Permission::where('key', $key)->value('id'))->pluck('roles.key')->sort()->values()->all();

    expect($holders('read_confidential_complaint'))->toBe(['board_director', 'oversight_director'])
        ->and($holders('handle_confidential_complaint'))->toBe(['board_director', 'oversight_director'])
        ->and(AuditLog::where('entity_type', Role::class)->where('entity_id', $role('executive_director'))->count())->toBe(2)
        // «آخر تحديث» of an old row: the last audit row that moved its status, else its filing.
        ->and($moved->fresh()->status_changed_at->toDateString())->toBe('2026-12-05')
        ->and($untouched->fresh()->status_changed_at->toDateString())->toBe('2026-12-08');

    // A key the command recreates goes to the confidential desk and nobody else.
    Permission::where('key', 'read_confidential_complaint')->delete();
    $this->artisan('sanabel:permissions-add-missing')->assertSuccessful();

    expect($holders('read_confidential_complaint'))->toBe(['board_director', 'oversight_director']);
});

// F — the review findings on T-497.

it('shows «آخر تحديث» as the day the status last moved, not the day anything was saved', function () {
    $user = userWithRole('donor');
    Donor::factory()->create(['user_id' => $user->id]);

    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0));
    $ticket = app(ComplaintService::class)->file(['subject_ar' => 'شكوى', 'body_ar' => 'نص.', 'category' => 'service'], actor: $user);

    $this->travelTo(now()->setDate(2026, 12, 9));
    $ticket->fresh()->update(['priority' => 'urgent']);

    expect($ticket->fresh()->status_changed_at->toDateString())->toBe('2026-12-01')
        ->and(app(ComplaintService::class)->publicView($ticket->fresh())['status_changed_at']->toDateString())->toBe('2026-12-01');

    $this->actingAs($user);
    Livewire::test(DonorPortal::class)
        ->assertSee(__('sanabel.complaint.updated_at').': 2026-12-01')
        ->assertDontSee('2026-12-09');

    $this->travelTo(now()->setDate(2026, 12, 12));
    $ticket->fresh()->update(['status' => 'in_progress', 'owner_id' => userWithRole('complaints_officer')->id]);

    expect($ticket->fresh()->status_changed_at->toDateString())->toBe('2026-12-12');
});

it('gives a signed-in reporter who typed no contact a follow-up that finds the ticket', function () {
    $user = userWithRole('donor', ['email' => 'donor-account@example.test']);
    $this->actingAs($user);

    $component = Livewire::test(ContactDesk::class);
    foreach (['name' => 'متبرع', 'phone' => '', 'email' => '', 'role' => 'donor', 'category' => 'service',
        'subject' => 'استفسار عن تبرعي', 'body' => 'أريد أن أعرف أين وصل تبرعي.', 'consent' => true] as $key => $value) {
        $component->set($key, $value);
    }

    $component->call('file')->assertHasNoErrors()
        ->assertSet('trackContact', 'donor-account@example.test')
        ->call('openDoor', 'track')
        ->call('track')
        ->assertSet('error', null)
        ->assertSet('tracked.reference_no', Complaint::sole()->reference_no);
});

it('reaches a family account with no phone of its own through its file’s phone', function () {
    $family = publishedCase(regionWithRates());
    $account = userWithRole('beneficiary');
    $family->forceFill(['user_id' => $account->id, 'phone_encrypted' => '0933111222'])->save();

    $own = userWithRole('donor');
    $own->forceFill(['phone_encrypted' => '0944555666'])->save();

    expect(app(NotificationService::class)->phoneOf($account->fresh()))->toBe('0933111222')
        ->and(app(NotificationService::class)->phoneOf($own->fresh()))->toBe('0944555666')
        // Not a family: no file to fall back on.
        ->and(app(NotificationService::class)->phoneOf(userWithRole('donor')))->toBeNull();
});

it('serves the attachment to whoever may handle the ticket, through the written-down door, and to nobody it is about', function () {
    Storage::fake(config('sanabel.media_disk'));
    passTwoFactor();
    $desk = t499Desk();

    $ordinary = t499Ticket([], UploadedFile::fake()->image('a.jpg', 400, 400));
    $againstDirector = t499Ticket(['against_office' => 'executive_director'], UploadedFile::fake()->image('b.jpg', 400, 400));

    $this->actingAs($desk['officer']);
    Livewire::test(EditComplaint::class, ['record' => $ordinary->getRouteKey()])
        ->assertSee(route('family.document', $ordinary->attachment_media_id), false);
    $this->get(route('family.document', $ordinary->attachment_media_id))->assertRedirect();
    $this->get(route('family.document', $againstDirector->attachment_media_id))->assertForbidden();

    // Each reader in a session of their own, past the second factor.
    $this->flushSession();
    $this->actingAs($desk['director']);
    passTwoFactor();
    $this->get(route('family.document', $againstDirector->attachment_media_id))->assertForbidden();

    $this->flushSession();
    $this->actingAs($desk['oversight']);
    passTwoFactor();
    $this->get(route('family.document', ['media' => $againstDirector->attachment_media_id, 'download' => 1]))->assertOk();

    expect(AuditLog::where('action', 'read')->where('entity_id', $ordinary->attachment_media_id)->where('actor_id', $desk['officer']->id)->exists())->toBeTrue()
        ->and(AuditLog::where('action', 'downloaded')->where('entity_id', $againstDirector->attachment_media_id)->where('actor_id', $desk['oversight']->id)->exists())->toBeTrue()
        ->and(AuditLog::where('result', 'refused')->where('entity_id', $againstDirector->attachment_media_id)->where('actor_id', $desk['director']->id)->exists())->toBeTrue();
});
