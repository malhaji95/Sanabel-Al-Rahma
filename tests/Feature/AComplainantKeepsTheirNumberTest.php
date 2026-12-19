<?php

/*
 | T-497 — the association, 19 December, after filing a confidential report
 | against the executive director:
 |
 |   «لا يوجد عند رفع المشتكي رقم الشكوى، يجب أن تظهر وتبقى لديه في حسابه
 |    من أجل مراجعة الشكوى … لم تصل الشكوى تدخل ما عم تلاقي أي بيانات
 |    للمشتكي من رقم جوال أو اسم أو إيميل».
 |
 | Three things: the number in place of the form and in the reporter's own
 | account; the reporter's details on the desk that acts on the ticket; and a
 | complaint about the executive director kept from the executive director.
 */

use App\Filament\Resources\ComplaintResource;
use App\Filament\Resources\ComplaintResource\Pages\EditComplaint;
use App\Livewire\ContactDesk;
use App\Livewire\DonorPortal;
use App\Livewire\FamilyPortal;
use App\Models\AppNotification;
use App\Models\Complaint;
use App\Models\Donor;
use App\Models\Setting;
use App\Services\ComplaintEscalation;
use App\Services\ComplaintService;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
});

function deskTicket($component, array $overrides = [])
{
    foreach (array_merge([
        'name' => 'سامر',
        'phone' => '0912345678',
        'email' => 'samer@example.test',
        'role' => 'visitor',
        'category' => 'service',
        'subject' => 'تأخر في الرد على طلبي',
        'body' => 'تقدمت بطلب منذ شهر ولم يصلني أي رد حتى الآن.',
        'consent' => true,
    ], $overrides) as $key => $value) {
        $component->set($key, $value);
    }

    return $component;
}

// 1 — the number, on the screen and in the account.

it('puts the reference in place of the form, with the line to keep it', function () {
    $component = deskTicket(Livewire::test(ContactDesk::class))->call('file')->assertHasNoErrors();

    $reference = Complaint::sole()->reference_no;

    $component->assertSet('reference', $reference)
        ->assertSee($reference)
        ->assertSee(__('sanabel.contact.keep_reference'))
        ->assertSee(__('sanabel.contact.copy_reference'))
        // The form is gone, so the number is the one thing on the card.
        ->assertDontSee(__('sanabel.contact.submit'))
        // And the follow-up door opens holding what it asks for.
        ->assertSet('trackReference', $reference)
        ->assertSet('trackContact', '0912345678')
        ->call('openDoor', 'track')
        ->call('track')
        ->assertSet('tracked.reference_no', $reference);
});

it('lists a signed-in donor’s complaints in their own account, and nothing of the desk', function () {
    $user = userWithRole('donor');
    Donor::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    deskTicket(Livewire::test(ContactDesk::class))->call('file')
        ->assertSee(__('sanabel.contact.kept_in_account'));

    $ticket = Complaint::sole();
    expect((int) $ticket->submitted_by)->toBe($user->id);

    $handler = userWithRole('complaints_officer', ['name' => 'موظف الشكاوى المكلف']);
    $ticket->forceFill([
        'owner_id' => $handler->id,
        'status' => 'resolved',
        'resolution_ar' => 'ملاحظة داخلية لا يراها المشتكي',
    ])->save();

    // Somebody else's ticket is not on this list.
    $other = app(ComplaintService::class)->file([
        'subject_ar' => 'شكوى زائر آخر', 'body_ar' => 'نص.', 'category' => 'service',
        'reporter_name_ar' => 'زائر', 'reporter_phone' => '0912345679',
    ]);

    Livewire::test(DonorPortal::class)
        ->assertSee(__('sanabel.complaint.mine'))
        ->assertSee($ticket->reference_no)
        ->assertSee(__('sanabel.complaint_status.resolved'))
        ->assertSee(__('sanabel.complaint.updated_at'))
        ->assertDontSee($other->reference_no)
        ->assertDontSee('ملاحظة داخلية لا يراها المشتكي')
        ->assertDontSee('موظف الشكاوى المكلف');
});

it('lists a family’s complaints on the family portal', function () {
    $family = publishedCase(regionWithRates());
    $account = userWithRole('beneficiary');
    $family->forceFill(['user_id' => $account->id])->save();

    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'لم يصلني المبلغ', 'body_ar' => 'راجعت المحفظة.', 'category' => 'payment',
    ], actor: $account, family: $family);

    $this->actingAs($account);

    Livewire::test(FamilyPortal::class)
        ->assertSee(__('sanabel.complaint.mine'))
        ->assertSee($ticket->reference_no)
        ->assertSee(__('sanabel.complaint_status.new'));
});

// 2 — the reporter's details on the desk that acts on the ticket.

it('shows the desk the reporter’s name, phone and address as given', function () {
    deskTicket(Livewire::test(ContactDesk::class))->call('file');
    $ticket = Complaint::sole();

    $this->actingAs(userWithRole('complaints_officer'));

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->assertSee(__('sanabel.complaint.reporter'))
        ->assertSee('سامر')
        ->assertSee('0912345678')
        ->assertSee('samer@example.test')
        ->assertSee(__('sanabel.complaint_role.visitor'));
});

it('reaches a signed-in reporter who typed no contact through the account', function () {
    $user = userWithRole('donor', ['email' => 'donor-account@example.test']);
    $this->actingAs($user);

    deskTicket(Livewire::test(ContactDesk::class), ['phone' => '', 'email' => ''])->call('file')->assertHasNoErrors();
    $ticket = Complaint::sole();

    $this->actingAs(userWithRole('complaints_officer'));

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->assertSee('donor-account@example.test');
});

it('shows a confidential reporter only to the desk that holds the confidential keys', function () {
    deskTicket(Livewire::test(ContactDesk::class)->call('openDoor', 'secret'), ['category' => 'confidential'])->call('file')->assertHasNoErrors();
    $ticket = Complaint::sole();

    expect($ticket->is_confidential)->toBeTrue();

    // The general desk does not reach the report at all.
    $this->actingAs(userWithRole('complaints_officer'))
        ->get(ComplaintResource::getUrl('edit', ['record' => $ticket]))
        ->assertNotFound();

    // T-499 — the oversight committee, which handles it (before: the deputy
    // executive director, who no longer reaches a confidential report).
    $this->actingAs(userWithRole('oversight_director'));

    Livewire::test(EditComplaint::class, ['record' => $ticket->getRouteKey()])
        ->assertSee('0912345678')
        ->assertSee('samer@example.test');
});

// 3 — a complaint about the executive director.

it('keeps a report the reporter names the executive director in from the executive director', function () {
    Setting::updateOrCreate(['key' => 'weekend_days'], ['value_json' => []]);

    $director = userWithRole('executive_director');
    $deputy = userWithRole('deputy_executive_director');
    $oversight = userWithRole('oversight_director');

    deskTicket(Livewire::test(ContactDesk::class)->call('openDoor', 'secret'), [
        'category' => 'confidential',
        'against' => 'executive_director',
    ])->call('file')->assertHasNoErrors();

    $ticket = Complaint::sole();

    expect((int) $ticket->against_user_id)->toBe($director->id)
        ->and($ticket->is_confidential)->toBeTrue();

    // The list, the ticket and its page.
    $this->actingAs($director);
    expect(ComplaintResource::getEloquentQuery()->pluck('id')->all())->not->toContain($ticket->id)
        ->and($director->can('view', $ticket))->toBeFalse()
        ->and($director->can('update', $ticket))->toBeFalse();
    $this->get(ComplaintResource::getUrl('edit', ['record' => $ticket]))->assertNotFound();

    // T-499 — nor the deputy: a confidential report goes to oversight, which
    // has it and is the one the late ticket wakes (before: the deputy).
    $this->actingAs($deputy);
    expect(ComplaintResource::getEloquentQuery()->pluck('id')->all())->not->toContain($ticket->id);

    $this->actingAs($oversight);
    expect(ComplaintResource::getEloquentQuery()->pluck('id')->all())->toContain($ticket->id);

    $ticket->forceFill(['created_at' => now()->subDays(30)])->saveQuietly();
    app(ComplaintEscalation::class)->run();

    expect(AppNotification::where('recipient_id', $director->id)->count())->toBe(0)
        ->and(AppNotification::where('recipient_id', $deputy->id)->count())->toBe(0)
        ->and(AppNotification::where('recipient_id', $oversight->id)->where('template_key', 'complaint_escalated')->exists())->toBeTrue();
});

it('names nobody when no one active holds the office, and refuses an office it does not offer', function () {
    userWithRole('executive_director', ['is_active' => false]);

    $ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'شكوى', 'body_ar' => 'نص.', 'category' => 'confidential',
        'reporter_name_ar' => 'زائر', 'reporter_phone' => '0912345678',
        'against_office' => 'executive_director',
    ]);

    expect($ticket->against_user_id)->toBeNull();

    expect(fn () => app(ComplaintService::class)->file([
        'subject_ar' => 'شكوى', 'body_ar' => 'نص.', 'category' => 'service',
        'reporter_name_ar' => 'زائر', 'reporter_phone' => '0912345678',
        'against_office' => 'admin',
    ]))->toThrow(RuntimeException::class, __('sanabel.complaints.unknown_office'));
});
