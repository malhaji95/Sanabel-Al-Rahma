<?php

/*
 | T-425 — «مركز الإشعارات متعدد القنوات»: «قوالب، تفضيلات، جدولة، إعادة
 | محاولة، بريد/داخل المنصة … مع عدم إرسال بيانات حساسة في نص الإشعار.»
 |
 | Acceptance: «فشل الإرسال يظهر ويعاد حسب سياسة Retry.»
 */

use App\Filament\Resources\AppNotificationResource;
use App\Filament\Resources\AppNotificationResource\Pages\ListAppNotifications;
use App\Models\AppNotification;
use App\Models\Region;
use App\Models\Setting;
use App\Models\User;
use App\Services\NotificationService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;

beforeEach(function () {
    seedCore();
    Carbon\Carbon::setTestNow('2026-12-13 10:00:00');
    $this->recipient = userWithRole('donor', ['email' => 'x@example.test']);
});

function queuedEmailFor(User $user, array $channels = ['email']): AppNotification
{
    app(NotificationService::class)->send($user->id, 'donation_verified', ['ref' => 'D-1'], $channels);

    return AppNotification::query()->latest('id')->firstOrFail();
}

function transportRefuses(): void
{
    Mail::shouldReceive('raw')->andThrow(new TransportException('550 rejected for x@example.test D-1'));
}

function aRowThat(User $user, string $status, int $attempts = 0): AppNotification
{
    $row = queuedEmailFor($user);
    $row->forceFill(['status' => $status, 'attempts' => $attempts, 'last_error' => 'TransportException'])->save();

    return $row;
}

it('keeps a send the transport refused as retrying, counted, with only the kind of error', function () {
    Log::spy();
    transportRefuses();
    $row = queuedEmailFor($this->recipient);

    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row->refresh();
    expect($row->status)->toBe('retrying')
        ->and($row->attempts)->toBe(1)
        ->and($row->last_error)->toBe('TransportException')
        ->and($row->last_error)->not->toContain('@')->not->toContain('D-1')
        ->and($row->next_attempt_at->equalTo(now()->addMinutes(10)))->toBeTrue();

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('log');
});

it('does not stop the rest of the batch at the first failure', function () {
    transportRefuses();
    $email = queuedEmailFor($this->recipient, ['email']);
    $inApp = queuedEmailFor($this->recipient, ['in_app']);

    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    expect($email->refresh()->status)->toBe('retrying')
        ->and($inApp->refresh()->status)->toBe('sent');
});

it('tries again only after the backoff and gives up after the policy\'s attempts', function () {
    Setting::put('notification_retry_max_attempts', 2);
    Setting::put('notification_retry_backoff_minutes', 5);
    Setting::forgetLoaded();
    transportRefuses();
    $row = queuedEmailFor($this->recipient);

    $this->artisan('sanabel:send-notifications')->assertSuccessful();
    expect($row->refresh()->attempts)->toBe(1);

    // Not due yet.
    $this->artisan('sanabel:send-notifications')->assertSuccessful();
    expect($row->refresh()->attempts)->toBe(1);

    Carbon\Carbon::setTestNow(now()->addMinutes(6));
    $this->artisan('sanabel:send-notifications')->assertSuccessful();
    $row->refresh();
    expect($row->attempts)->toBe(2)
        ->and($row->status)->toBe('failed')
        ->and($row->next_attempt_at)->toBeNull();

    Carbon\Carbon::setTestNow(now()->addDay());
    $this->artisan('sanabel:send-notifications')->assertSuccessful();
    expect($row->refresh()->attempts)->toBe(2);
});

it('sends on the retry once the transport recovers', function () {
    Mail::shouldReceive('raw')->once()->andThrow(new TransportException('550'));
    Mail::shouldReceive('raw')->once()->andReturnNull();
    $row = queuedEmailFor($this->recipient);

    $this->artisan('sanabel:send-notifications')->assertSuccessful();
    expect($row->refresh()->status)->toBe('retrying');

    Carbon\Carbon::setTestNow(now()->addMinutes(11));
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row->refresh();
    expect($row->status)->toBe('sent')
        ->and($row->sent_at)->not->toBeNull()
        ->and($row->attempts)->toBe(2)
        ->and($row->next_attempt_at)->toBeNull();
});

it('lists failed and retrying sends for the administrator, and keeps everyone else out', function () {
    $failed = aRowThat($this->recipient, 'failed', 3);
    $retrying = aRowThat($this->recipient, 'retrying', 1);
    $sent = aRowThat($this->recipient, 'sent', 1);

    passTwoFactor();
    $this->actingAs(userWithRole('admin'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListAppNotifications::class)
        ->assertCanSeeTableRecords([$failed, $retrying])
        ->assertCanNotSeeTableRecords([$sent]);

    $this->actingAs(userWithRole('case_officer'));
    $this->get(AppNotificationResource::getUrl('index'))->assertForbidden();
});

it('retries now from the list, and a read-only overseer cannot', function () {
    Mail::fake();
    $failed = aRowThat($this->recipient, 'failed', 3);

    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->actingAs(userWithRole('council'));
    Livewire::test(ListAppNotifications::class)
        ->assertCanSeeTableRecords([$failed])
        ->assertTableActionHidden('retry_now', $failed);

    $this->actingAs(userWithRole('admin'));
    Livewire::test(ListAppNotifications::class)->callTableAction('retry_now', $failed);

    $failed->refresh();
    expect($failed->status)->toBe('sent')
        ->and($failed->attempts)->toBe(4);
});

it('sends a row once when the scheduler and retry now both hold the same copy', function () {
    $sends = 0;
    Mail::shouldReceive('raw')->andReturnUsing(function () use (&$sends) {
        $sends++;
    });
    $row = aRowThat($this->recipient, 'retrying', 1);

    $scheduler = AppNotification::findOrFail($row->id);
    $button = AppNotification::findOrFail($row->id);

    $service = app(NotificationService::class);
    $first = $service->deliver($scheduler);
    $second = $service->deliver($button);

    $row->refresh();
    expect($sends)->toBe(1)
        ->and($first)->toBeTrue()
        ->and($second)->toBeFalse()
        ->and($row->status)->toBe('sent')
        ->and($row->attempts)->toBe(2);
});

it('shows a region-limited account only the sends to people in its own subtree', function () {
    $home = Region::factory()->governorate()->create();
    $away = Region::factory()->governorate()->create();

    $supervisor = userWithRole('area_supervisor', ['region_id' => $home->id]);
    grantPermission($supervisor, 'edit_config');

    $inside = aRowThat(userWithRole('delegate', ['region_id' => $home->id, 'email' => 'in@example.test']), 'failed', 3);
    $outside = aRowThat(userWithRole('delegate', ['region_id' => $away->id, 'email' => 'out@example.test']), 'failed', 3);
    $donor = aRowThat($this->recipient, 'failed', 3);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($supervisor);

    Livewire::test(ListAppNotifications::class)
        ->assertCanSeeTableRecords([$inside])
        ->assertCanNotSeeTableRecords([$outside, $donor]);
});

it('does not send again when retry now loads the row while the first send is still going', function () {
    $sends = 0;
    $inner = null;
    $row = aRowThat($this->recipient, 'retrying', 1);

    // The mail server is slow: while it answers, somebody presses «retry now»
    // on a copy loaded after the row was taken.
    Mail::shouldReceive('raw')->andReturnUsing(function () use (&$sends, &$inner, $row) {
        $sends++;

        if ($sends === 1) {
            $inner = app(NotificationService::class)->deliver(AppNotification::findOrFail($row->id));
        }
    });

    $first = app(NotificationService::class)->deliver(AppNotification::findOrFail($row->id));

    $row->refresh();
    expect($sends)->toBe(1)
        ->and($first)->toBeTrue()
        ->and($inner)->toBeFalse()
        ->and($row->status)->toBe('sent')
        ->and($row->attempts)->toBe(2)
        ->and($row->sending_until)->toBeNull();
});

it('leaves a row under a live lease to its sender, and frees it once the lease runs out', function () {
    $sends = 0;
    Mail::shouldReceive('raw')->andReturnUsing(function () use (&$sends) {
        $sends++;
    });
    $row = aRowThat($this->recipient, 'retrying', 1);

    // A sender took it ten minutes' lease ago and has not answered yet.
    $row->forceFill([
        'attempts' => 2,
        'next_attempt_at' => now()->subMinute(),
        'sending_until' => now()->addMinutes(10),
    ])->save();

    expect(app(NotificationService::class)->deliver(AppNotification::findOrFail($row->id)))->toBeFalse();
    $this->artisan('sanabel:send-notifications')->assertSuccessful();
    expect($sends)->toBe(0)
        ->and($row->refresh()->attempts)->toBe(2);

    // That sender died mid-send; once the lease is over the row is free again.
    Carbon\Carbon::setTestNow(now()->addMinutes(11));
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row->refresh();
    expect($sends)->toBe(1)
        ->and($row->status)->toBe('sent')
        ->and($row->attempts)->toBe(3)
        ->and($row->sending_until)->toBeNull();
});

it('tells the administrator the row is being sent, not failing, when retry now finds it held', function () {
    Mail::shouldReceive('raw')->never();
    $row = aRowThat($this->recipient, 'failed', 3);
    $row->forceFill(['sending_until' => now()->addMinutes(10)])->save();

    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(userWithRole('admin'));

    Livewire::test(ListAppNotifications::class)
        ->callTableAction('retry_now', $row)
        ->assertNotified(__('sanabel.notification_delivery.sending_now'));

    expect($row->refresh()->attempts)->toBe(3);
});

it('still holds a row for a while when the lease setting is zero', function () {
    Setting::put('notification_send_lease_minutes', 0);
    Setting::forgetLoaded();

    $row = aRowThat($this->recipient, 'retrying', 1);
    $held = null;

    Mail::shouldReceive('raw')->andReturnUsing(function () use (&$held, $row) {
        $held = AppNotification::findOrFail($row->id)->sending_until;
    });

    expect(app(NotificationService::class)->deliver(AppNotification::findOrFail($row->id)))->toBeTrue()
        ->and($held)->not->toBeNull()
        ->and($held->isAfter(now()))->toBeTrue();
});

it('says the reasons the service writes itself in Arabic, and a transport\'s error as it is', function () {
    // T-451 — «no_address» and «no_phone» were printed raw.
    $noAddress = aRowThat($this->recipient, 'failed', 1);
    $noAddress->forceFill(['last_error' => 'no_address'])->save();
    $noPhone = aRowThat($this->recipient, 'failed', 1);
    $noPhone->forceFill(['last_error' => 'no_phone'])->save();
    $transport = aRowThat($this->recipient, 'retrying', 1);

    passTwoFactor();
    $this->actingAs(userWithRole('admin'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListAppNotifications::class)
        ->assertTableColumnFormattedStateSet('last_error', __('sanabel.notification_delivery.errors.no_address'), $noAddress)
        ->assertTableColumnFormattedStateSet('last_error', __('sanabel.notification_delivery.errors.no_phone'), $noPhone)
        ->assertTableColumnFormattedStateSet('last_error', 'TransportException', $transport)
        ->assertDontSee('no_address')
        ->assertDontSee('no_phone');
});

it('says the short message channel\'s own reasons in Arabic too', function () {
    // T-452 — sms_off, not_configured, bad_number, too_long and http_<code>.
    passTwoFactor();
    $this->actingAs(userWithRole('admin'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    foreach (['sms_off', 'not_configured', 'bad_number', 'too_long'] as $code) {
        $row = aRowThat($this->recipient, 'failed', 1);
        $row->forceFill(['last_error' => $code])->save();
        Livewire::test(ListAppNotifications::class)
            ->assertTableColumnFormattedStateSet('last_error', __('sanabel.notification_delivery.errors.'.$code), $row);
    }

    $http = aRowThat($this->recipient, 'failed', 1);
    $http->forceFill(['last_error' => 'http_503'])->save();

    Livewire::test(ListAppNotifications::class)
        ->assertTableColumnFormattedStateSet('last_error', __('sanabel.notification_delivery.errors.http', ['status' => '503']), $http)
        ->assertDontSee('http_503')
        ->assertDontSee('not_configured');
});
