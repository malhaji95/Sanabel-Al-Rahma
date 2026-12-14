<?php

/*
 | T-446 — docs/01-scope.md, phase 1: «Notifications (in-app + email)». The
 | in-app rows were written and never shown to the account they were written
 | to, and nothing marked one read. Now a bell in every panel and a page on
 | the public site list them, for their own reader and nobody else.
 */

use App\Filament\Pages\Inbox;
use App\Livewire\NotificationBell;
use App\Livewire\PortalNotifications;
use App\Models\AppNotification;
use App\Models\User;
use App\Services\NotificationService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
});

function noticeFor(User $user, string $ref, array $channels = ['in_app']): AppNotification
{
    app(NotificationService::class)->send($user->id, 'donation_verified', ['ref' => $ref], $channels);

    return AppNotification::query()->latest('id')->firstOrFail();
}

it('lists in the panel bell only the signed-in account\'s own in-app notices, rendered from their template', function () {
    $officer = userWithRole('case_officer');
    $other = userWithRole('case_officer');
    noticeFor($officer, 'D-MINE-1');
    noticeFor($officer, 'D-MINE-MAIL', ['email']);
    noticeFor($other, 'D-THEIRS-1');

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs($officer)
        ->test(NotificationBell::class)
        ->assertSee(__('notifications.donation_verified.subject'))
        ->assertSee('D-MINE-1')
        ->assertDontSee('D-MINE-MAIL')
        ->assertDontSee('D-THEIRS-1')
        ->assertViewHas('unread', 1);
});

it('counts the unread notices, and opening one marks it read', function () {
    $officer = userWithRole('case_officer');
    $first = noticeFor($officer, 'D-1');
    noticeFor($officer, 'D-2');
    noticeFor($officer, 'D-3');

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $bell = Livewire::actingAs($officer)->test(NotificationBell::class)->assertViewHas('unread', 3);

    $bell->call('open', $first->id)->assertViewHas('unread', 2);

    $first->refresh();
    expect($first->status)->toBe('read')
        ->and($first->read_at)->not->toBeNull()
        ->and(AppNotification::unreadCountFor($officer))->toBe(2);

    $bell->call('markAllRead')->assertViewHas('unread', 0);
    expect(AppNotification::query()->inboxOf($officer)->whereNull('read_at')->count())->toBe(0)
        ->and(AppNotification::query()->inboxOf($officer)->where('status', 'read')->count())->toBe(3);
});

it('never opens or marks another account\'s notice', function () {
    $officer = userWithRole('case_officer');
    $other = userWithRole('case_officer');
    $theirs = noticeFor($other, 'D-THEIRS');

    expect(Gate::forUser($officer)->allows('open', $theirs))->toBeFalse()
        ->and(Gate::forUser($other)->allows('open', $theirs))->toBeTrue();

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    // Not found, not forbidden: the row is outside the reader's inbox, so
    // the screen answers as if it did not exist (404 over HTTP).
    expect(fn () => Livewire::actingAs($officer)->test(NotificationBell::class)->call('open', $theirs->id))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => Livewire::actingAs($officer)->test(PortalNotifications::class)->call('open', $theirs->id))
        ->toThrow(ModelNotFoundException::class);

    expect($theirs->refresh()->read_at)->toBeNull();

    // «Mark all read» is the reader's own rows only.
    Livewire::actingAs($officer)->test(PortalNotifications::class)->call('markAllRead');

    expect($theirs->refresh()->read_at)->toBeNull()
        ->and($theirs->status)->not->toBe('read');
});

it('shows the whole inbox on its own panel page, a page at a time, and only the reader\'s rows', function () {
    $officer = userWithRole('case_officer');
    $other = userWithRole('case_officer');
    $mine = noticeFor($officer, 'D-MINE-PAGE');
    $theirs = noticeFor($other, 'D-THEIRS-PAGE');

    $this->actingAs($officer)
        ->get(Inbox::getUrl(panel: 'admin'))
        ->assertOk()
        ->assertSee('D-MINE-PAGE')
        ->assertDontSee('D-THEIRS-PAGE')
        // The bell is in the panel's top bar.
        ->assertSee('data-testid="inbox-bell"', false);

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::actingAs($officer)->test(Inbox::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs])
        ->callTableAction('open', $mine);

    expect($mine->refresh()->status)->toBe('read');
});

it('puts the bell and the inbox in the other panels too', function () {
    $association = userWithRole('association');
    noticeFor($association, 'D-ASSOCIATION');

    $this->actingAs($association)
        ->get(Inbox::getUrl(panel: 'association'))
        ->assertOk()
        ->assertSee('D-ASSOCIATION')
        ->assertSee('data-testid="inbox-bell"', false);
});

it('gives a donor a «الإشعارات» page with their own notices and an unread dot on the account tab', function () {
    $donor = userWithRole('donor');
    $other = userWithRole('donor');
    $mine = noticeFor($donor, 'D-DONOR-MINE');
    noticeFor($other, 'D-DONOR-THEIRS');

    $this->actingAs($donor)
        ->get(route('portal.notifications'))
        ->assertOk()
        ->assertSee(__('sanabel.inbox.title'))
        ->assertSee('D-DONOR-MINE')
        ->assertDontSee('D-DONOR-THEIRS')
        ->assertSee('data-testid="tab-unread-dot"', false);

    Livewire::actingAs($donor)->test(PortalNotifications::class)
        ->call('open', $mine->id);

    expect($mine->refresh()->status)->toBe('read');

    $this->actingAs($donor)
        ->get(route('portal.notifications'))
        ->assertDontSee('data-testid="tab-unread-dot"', false);
});

it('gives a household the same page from its own file', function () {
    $family = userWithRole('beneficiary');
    noticeFor($family, 'D-FAMILY');

    $this->actingAs($family)
        ->get(route('portal.notifications'))
        ->assertOk()
        ->assertSee('D-FAMILY')
        ->assertSee('data-testid="tab-unread-dot"', false);
});

it('fails a mail with no address to go to instead of marking it sent', function () {
    Mail::fake();
    $nobody = userWithRole('donor', ['email' => '']);
    $row = noticeFor($nobody, 'D-NOWHERE', ['email']);

    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row->refresh();
    expect($row->status)->toBe('failed')
        ->and($row->last_error)->toBe('no_address')
        ->and($row->sent_at)->toBeNull()
        ->and($row->next_attempt_at)->toBeNull();
});
