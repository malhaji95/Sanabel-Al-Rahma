<?php

/*
 | T-481 — the gaps the inventory of the forty notifications found, before
 | the association approves the notification system for launch.
 |
 | The gateway is never called from here: every request is faked, and the
 | credentials are made up for the test.
 */

use App\Filament\Resources\AppNotificationResource\Pages\ListAppNotifications;
use App\Models\AppNotification;
use App\Models\Beneficiary;
use App\Models\Disbursement;
use App\Models\Donor;
use App\Models\NotificationTemplate;
use App\Models\Provider;
use App\Models\Setting;
use App\Models\User;
use App\Services\ComplaintService;
use App\Services\DisbursementService;
use App\Services\HealthPathService;
use App\Services\NotificationService;
use App\Services\SecurityAlerts;
use App\Services\SponsorshipService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    config()->set('services.mtn_sms.user', 'sanabel-test');
    config()->set('services.mtn_sms.pass', 'pw-T481-xyz');
    config()->set('services.mtn_sms.from', 'Sanabel');
    Setting::put('sms_enabled', true);
    Http::preventStrayRequests();
    Http::fake(fn () => Http::response('OK', 200));
    $this->region = regionWithRates();
    $this->service = app(DisbursementService::class);
    $this->treasurer = userWithRole('treasurer');
});

/** The family notices go by SMS too, as the association may tick them. */
function t481Sms(string ...$keys): void
{
    foreach ($keys as $key) {
        NotificationTemplate::query()->where('key', $key)->firstOrFail()
            ->update(['channels' => ['in_app', 'email', 'sms']]);
    }
}

/** A file whose phone is a Syrian mobile, with no account or an inactive one. */
function t481File(?User $account = null, string $phone = '0933111222'): Beneficiary
{
    $file = publishedCase(test()->region);
    $file->forceFill(['phone_encrypted' => $phone, 'user_id' => $account?->id])->save();

    return $file->refresh();
}

/** A transfer to the file, recorded as moved. */
function t481Paid(Beneficiary $file, ?User $raisedBy = null): Disbursement
{
    $service = test()->service;
    $line = $service->confirm($file, 9_000, $raisedBy ?? userWithRole('case_officer'));
    $order = $service->gather([$line], test()->treasurer);
    $service->submit($order);
    $service->approve($order, userWithRole('executive_director'));

    return $service->execute($line->refresh(), test()->treasurer, 'TRF-T481-'.$line->id, proof: transferProof());
}

function t481FileRows(Beneficiary $file): Collection
{
    return AppNotification::query()->where('beneficiary_id', $file->id)->get();
}

// Point 1 — a family with no active account.

it('texts a family with no account that a transfer is waiting for it, on the phone of its file', function () {
    t481Sms('disbursement_to_confirm');
    $file = t481File();

    $payment = t481Paid($file);

    $row = t481FileRows($file)->sole();
    expect($row->channel)->toBe('sms')
        ->and($row->recipient_id)->toBeNull()
        ->and($row->template_key)->toBe('disbursement_to_confirm')
        ->and($row->event_ref)->toBe('disbursement:'.$payment->id)
        ->and($row->payload_json['file_number'])->toBe($file->file_number)
        // Rule 10 — the number is never on the row.
        ->and(json_encode($row->getAttributes()))->not->toContain('933111222');

    expect(app(NotificationService::class)->deliver($row))->toBeTrue();

    Http::assertSent(fn (Request $request) => $request['Gsm'] === '963933111222');
    expect($row->refresh()->status)->toBe('sent');
});

it('texts the file, not the account, when the family account is switched off', function () {
    t481Sms('disbursement_to_confirm');
    $account = userWithRole('beneficiary', ['is_active' => false]);
    $file = t481File($account);

    t481Paid($file);

    expect(t481FileRows($file))->toHaveCount(1)
        ->and(AppNotification::where('recipient_id', $account->id)->count())->toBe(0);
});

it('leaves a family with an active account to its account', function () {
    t481Sms('disbursement_to_confirm');
    $account = userWithRole('beneficiary');
    $file = t481File($account);

    t481Paid($file);

    expect(t481FileRows($file))->toHaveCount(0)
        ->and(AppNotification::where('recipient_id', $account->id)->where('template_key', 'disbursement_to_confirm')->pluck('channel')->sort()->values()->all())
        ->toContain('in_app');
});

it('writes nothing to the file unless the template is on with SMS, MTN is on and the number is Syrian', function () {
    $file = t481File();
    $send = fn (string $event) => app(NotificationService::class)
        ->toFamily($file, 'health_path_issued', ['file_number' => $file->file_number], $event);

    // SMS not ticked on the template.
    $send('a');
    expect(t481FileRows($file))->toHaveCount(0);

    t481Sms('health_path_issued');

    // The template switched off.
    NotificationTemplate::for('health_path_issued')->update(['enabled' => false]);
    $send('b');
    expect(t481FileRows($file))->toHaveCount(0);
    NotificationTemplate::for('health_path_issued')->update(['enabled' => true]);

    // MTN switched off.
    Setting::put('sms_enabled', false);
    Setting::forgetLoaded();
    $send('c');
    expect(t481FileRows($file))->toHaveCount(0);
    Setting::put('sms_enabled', true);
    Setting::forgetLoaded();

    // A number that is not a Syrian mobile.
    $file->forceFill(['phone_encrypted' => '+44 7700 900123'])->save();
    $send('d');
    expect(t481FileRows($file))->toHaveCount(0);

    $file->forceFill(['phone_encrypted' => '0933111222'])->save();
    $send('e');
    expect(t481FileRows($file)->pluck('event_ref')->all())->toBe(['e']);
});

it('texts a family once about one thing, however often the step is repeated', function () {
    t481Sms('disbursement_to_confirm');
    $file = t481File();

    foreach ([1, 2, 3] as $ignored) {
        app(NotificationService::class)->toFamily($file, 'disbursement_to_confirm', ['file_number' => $file->file_number], 'disbursement:77');
    }
    app(NotificationService::class)->toFamily($file, 'disbursement_to_confirm', ['file_number' => $file->file_number], 'disbursement:78');

    expect(t481FileRows($file)->pluck('event_ref')->sort()->values()->all())->toBe(['disbursement:77', 'disbursement:78']);
});

it('texts a family with no account that its health path card was issued, or its request declined', function () {
    t481Sms('health_path_issued', 'health_path_declined');
    $file = t481File();
    $provider = Provider::factory()->create(['type' => 'doctor', 'status' => 'active', 'region_id' => $this->region->id]);
    $handler = userWithRole('case_officer');
    $health = app(HealthPathService::class);

    $issued = $health->apply($file, 'doctor');
    $health->issue($issued, $provider, $handler);
    $declined = $health->apply($file->refresh(), 'pharmacy');
    $health->decline($declined, $handler, 'لا يوجد صيدلية متعاقدة');

    expect(t481FileRows($file)->pluck('event_ref', 'template_key')->all())->toEqual([
        'health_path_issued' => 'referral_request:'.$issued->id,
        'health_path_declined' => 'referral_request:'.$declined->id,
    ]);
});

it('shows a family row on the failures screen as the family with no account, to whoever covers the file', function () {
    t481Sms('disbursement_to_confirm');
    $home = $this->region;
    $file = t481File();
    $elsewhere = publishedCase(regionWithRates());
    $elsewhere->forceFill(['phone_encrypted' => '0944555666'])->save();

    foreach ([$file, $elsewhere] as $i => $case) {
        app(NotificationService::class)->toFamily($case, 'disbursement_to_confirm', ['file_number' => $case->file_number], 'disbursement:'.$i);
    }

    [$inside, $outside] = [t481FileRows($file)->sole(), t481FileRows($elsewhere)->sole()];
    AppNotification::query()->whereKey([$inside->id, $outside->id])->update(['status' => 'failed', 'attempts' => 3, 'last_error' => 'http_503']);

    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->actingAs(userWithRole('admin'));
    Livewire::test(ListAppNotifications::class)
        ->assertCanSeeTableRecords([$inside, $outside])
        ->assertSee(__('sanabel.notification_delivery.family_no_account'));

    $supervisor = userWithRole('area_supervisor', ['region_id' => $home->id]);
    grantPermission($supervisor, 'edit_config');

    $this->actingFreshly($supervisor);
    Livewire::test(ListAppNotifications::class)
        ->assertCanSeeTableRecords([$inside])
        ->assertCanNotSeeTableRecords([$outside]);
});

// Point 2 — complaint_received.

it('acknowledges a complaint to the account that filed it, with its reference only', function () {
    $donor = userWithRole('donor');

    $complaint = app(ComplaintService::class)->file([
        'subject_ar' => 'تأخر الرد',
        'body_ar' => 'لم يصلني رد على استفساري عن التبرع',
        'category' => 'other',
    ], actor: $donor);

    $rows = AppNotification::where('recipient_id', $donor->id)->where('template_key', 'complaint_received')->get();
    expect($rows->pluck('channel')->all())->toContain('in_app')
        ->and($rows->first()->payload_json)->toBe(['reference_no' => $complaint->reference_no]);

    $body = app(NotificationService::class)->render($rows->first())['body'];
    expect($body)->toContain($complaint->reference_no)
        ->not->toContain('تأخر الرد')->not->toContain('استفساري');
});

it('acknowledges a complaint a family with no account files about its own file, by SMS', function () {
    t481Sms('complaint_received');
    $file = t481File(userWithRole('beneficiary', ['is_active' => false]));

    $complaint = app(ComplaintService::class)->file([
        'subject_ar' => 'مبلغ لم يصل',
        'body_ar' => 'لم يصلنا شيء',
        'category' => 'payment',
        'reporter_phone' => '0933111222',
    ], family: $file);

    $row = t481FileRows($file)->sole();
    expect($row->template_key)->toBe('complaint_received')
        ->and($row->event_ref)->toBe('complaint:'.$complaint->id)
        ->and($row->payload_json)->toBe(['reference_no' => $complaint->reference_no]);
});

it('acknowledges the complaint a family opens when the money did not arrive', function () {
    $account = userWithRole('beneficiary');
    $file = t481File($account);
    $payment = t481Paid($file);

    $this->service->disputeReceipt($payment, $account, 'لم يصلني المبلغ');

    $row = AppNotification::where('recipient_id', $account->id)->where('template_key', 'complaint_received')->where('channel', 'in_app')->sole();
    expect($row->payload_json)->toBe(['reference_no' => $payment->refresh()->complaint->reference_no]);
});

// Point 3 — delivery_confirmed.

it('tells the account that raised the transfer that the family confirmed it', function () {
    $account = userWithRole('beneficiary');
    $file = t481File($account);
    $raiser = userWithRole('data_officer');
    $payment = t481Paid($file, $raiser);

    $this->service->confirmReceipt($payment, $account);

    $row = AppNotification::where('template_key', 'delivery_confirmed')->where('channel', 'in_app')->sole();
    expect($row->recipient_id)->toBe($raiser->id)
        ->and($row->payload_json)->toBe(['file_number' => $file->file_number]);
});

it('tells nobody when nobody is recorded as raising the transfer', function () {
    $account = userWithRole('beneficiary');
    $payment = t481Paid(t481File($account));
    $payment->forceFill(['confirmed_by' => null])->save();

    $this->service->confirmReceipt($payment->refresh(), $account);

    expect(AppNotification::where('template_key', 'delivery_confirmed')->count())->toBe(0);
});

// Point 4 — health_path_requested reaches the health path.

/*
 | T-490 — T-481 told the officer of the file's area and not an officer of
 | another; T-472 made the officer governorate-wide, «يكون نطاق اطلاعه … في
 | كامل محافظة درعا، وكذلك مدير المسار الصحي». Every officer hears of every
 | asking now, wherever their account was placed; a stopped account does not.
 */
it('tells the health path manager and every health path officer of a new asking', function () {
    $file = t481File();
    $manager = userWithRole('health_path_manager');
    $officer = userWithRole('health_path_officer', ['region_id' => $this->region->id]);
    $elsewhere = userWithRole('health_path_officer', ['region_id' => regionWithRates()->id]);
    $stopped = userWithRole('health_path_officer', ['is_active' => false]);
    $issuer = userWithRole('case_officer');

    app(HealthPathService::class)->apply($file, 'doctor');

    $told = AppNotification::where('template_key', 'health_path_requested')->where('channel', 'in_app')->pluck('recipient_id')->all();
    expect($told)->toContain($manager->id)->toContain($officer->id)->toContain($elsewhere->id)->toContain($issuer->id)
        ->not->toContain($stopped->id);
});

// Point 5 — security_alert in words.

it('says the kind of change in a security alert in Arabic, not as a class and event', function () {
    Setting::put('security_alert_roles', ['admin']);
    $admin = userWithRole('admin');
    $watched = userWithRole('donor');

    $watched->update(['is_active' => false]);

    $row = AppNotification::where('recipient_id', $admin->id)->where('template_key', 'security_alert')
        ->where('channel', 'in_app')->latest('id')->first();
    $body = app(NotificationService::class)->render($row)['body'];

    expect($row->payload_json['ref'])->toBe('User.updated')
        ->and($body)->toContain('تعديل حساب مستخدم')
        ->not->toContain('User')->not->toContain('updated');

    expect(SecurityAlerts::label('Unknown.thing'))->toBe(__('sanabel.security_alert_ref.generic'))
        ->and(SecurityAlerts::label('Media.deleted'))->toBe('حذف مستند محفوظ');
});

// Point 6 — sponsorship_lapsed carries the real number.

it('says how many unpaid instalments lapsed the sponsorship, as the settings have it', function () {
    Setting::put('sponsorship_lapse_after_unpaid', 3);
    Setting::forgetLoaded();
    $donor = Donor::factory()->create(['user_id' => userWithRole('donor')->id]);
    $sponsorship = app(SponsorshipService::class)->create([
        'donor_id' => $donor->id,
        'beneficiary_id' => publishedCase($this->region)->id,
        'amount' => 20_000,
        'start_date' => now()->subMonths(5)->startOfMonth()->toDateString(),
        'end_date' => now()->addMonths(3)->startOfMonth()->toDateString(),
    ]);

    app(SponsorshipService::class)->markOverdueAndLapse();

    $row = AppNotification::where('template_key', 'sponsorship_lapsed')->where('channel', 'in_app')->sole();
    $body = app(NotificationService::class)->render($row)['body'];

    expect($row->payload_json)->toBe(['id' => $sponsorship->id, 'count' => 3])
        ->and($body)->toContain('3')
        ->not->toContain('قسطين')->not->toContain(':count');
});

// Point 7 — an in-app row is not refused after the fact.

it('does not mark an in-app notice failed when its template is switched off after it was written', function () {
    $donor = userWithRole('donor', ['email' => 'd@example.test']);
    app(NotificationService::class)->send($donor->id, 'donation_verified', ['ref' => 'D-1']);
    NotificationTemplate::for('donation_verified')->update(['enabled' => false]);

    $inApp = AppNotification::where('channel', 'in_app')->sole();
    $email = AppNotification::where('channel', 'email')->sole();

    app(NotificationService::class)->deliver($inApp);
    app(NotificationService::class)->deliver($email);

    expect($inApp->refresh()->status)->toBe('sent')
        ->and($inApp->last_error)->toBeNull()
        ->and($email->refresh()->status)->toBe('failed')
        ->and($email->last_error)->toBe('template_off');
});

it('finishes its own migration when a first run stopped half way', function () {
    $migration = require base_path('database/migrations/2026_12_15_230000_a_family_without_an_account_hears_by_sms.php');

    // What MariaDB leaves when the index failed after the columns went in.
    Schema::table('app_notifications', fn ($table) => $table->dropUnique('app_notifications_family_event_unique'));

    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('app_notifications', 'beneficiary_id'))->toBeTrue()
        ->and(Schema::hasColumn('app_notifications', 'event_ref'))->toBeTrue()
        ->and(Schema::hasIndex('app_notifications', 'app_notifications_family_event_unique'))->toBeTrue();
});

it('reads a lapse notice written before its count was carried with the number the setting holds', function () {
    Setting::put('sponsorship_lapse_after_unpaid', 3);
    Setting::forgetLoaded();

    $notice = AppNotification::create([
        'recipient_id' => userWithRole('donor')->id,
        'channel' => 'in_app',
        'template_key' => 'sponsorship_lapsed',
        'payload_json' => ['file_number' => 'SWA-0009'],
        'status' => 'sent',
    ]);

    $body = app(NotificationService::class)->render($notice)['body'];

    expect($body)->toContain('3')->not->toContain(':count');
});

it('tells a family with no account where to confirm without asking it to sign in', function () {
    foreach (['disbursement_to_confirm', 'health_path_issued', 'health_path_declined'] as $key) {
        expect(__('notifications.'.$key.'.body'))->not->toContain('تسجيل الدخول')->toContain('مندوبكم');
    }
});
