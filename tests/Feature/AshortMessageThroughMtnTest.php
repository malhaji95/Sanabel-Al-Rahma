<?php

/*
 | T-438 — an SMS channel through MTN Syria's HTTP gateway, beside email and
 | in-app. The gateway is never called from here: every request is faked.
 |
 | The credentials below are made up for the test and exist nowhere else.
 */

use App\Filament\Pages\ManageSettings;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\NotificationTemplate;
use App\Models\Region;
use App\Models\Setting;
use App\Models\User;
use App\Services\Money;
use App\Services\MtnSms;
use App\Services\NotificationService;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications as NotificationTray;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

const FAKE_SMS_PASS = 'pw-T438-xyz';

beforeEach(function () {
    seedCore();
    Carbon\Carbon::setTestNow('2026-12-13 10:00:00');
    config()->set('services.mtn_sms.user', 'sanabel-test');
    config()->set('services.mtn_sms.pass', FAKE_SMS_PASS);
    config()->set('services.mtn_sms.from', 'Sanabel');
    Http::preventStrayRequests();
});

function smsOn(): void
{
    Setting::put('sms_enabled', true);
}

function phoneUser(string $phone = '0933123456'): User
{
    return userWithRole('donor', ['phone_encrypted' => $phone]);
}

/** The household's own notice, as DisbursementService sends it. */
function disbursementNoticeTo(User $user): void
{
    app(NotificationService::class)->send($user->id, 'disbursement_to_confirm', [
        'file_number' => 'SWA-0042',
        'amount' => '250,000 '.Money::short('SYP'),
    ]);
}

function smsRow(): ?AppNotification
{
    return AppNotification::query()->where('channel', 'sms')->latest('id')->first();
}

it('writes the text as UTF-16BE hex', function () {
    expect(MtnSms::hex('ابت'))->toBe('06270628062a')
        ->and(MtnSms::hex('A'))->toBe('0041');
});

it('says Arabic when the text holds an Arabic letter, and English otherwise', function () {
    expect(MtnSms::lang('رسالة تجربة'))->toBe(0)
        ->and(MtnSms::lang('Test 123 from Sanabel'))->toBe(1)
        ->and(MtnSms::lang('SWA-0042 ملفكم'))->toBe(0);
});

it('reads a Syrian mobile number written any of the usual ways as 9639xxxxxxxx', function () {
    foreach (['0933123456', '+963933123456', '00963933123456', '0933 123 456', '٠٩٣٣١٢٣٤٥٦', '963933123456'] as $typed) {
        expect(MtnSms::number($typed))->toBe('963933123456', $typed);
    }

    // A landline, a Jordanian mobile, half a number and nothing at all.
    foreach (['0112345678', '+962791234567', '093312', '', null] as $typed) {
        expect(MtnSms::number($typed))->toBeNull();
    }
});

it('is off out of the box, even with the gateway configured', function () {
    Http::fake();

    expect(config('sanabel.setting_defaults.sms_enabled'))->toBeFalse()
        ->and(MtnSms::enabled())->toBeFalse();

    disbursementNoticeTo(phoneUser());
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    expect(smsRow())->toBeNull();
    Http::assertNothingSent();
});

it('queues nothing and calls nothing without credentials, even when switched on', function () {
    Http::fake();
    smsOn();
    config()->set('services.mtn_sms.pass', '');

    disbursementNoticeTo(phoneUser());

    expect(smsRow())->toBeNull();

    // A row queued while the server had them, sent after they were removed.
    $row = AppNotification::create([
        'channel' => 'sms', 'recipient_id' => phoneUser('0944111222')->id,
        'template_key' => 'disbursement_to_confirm', 'payload_json' => [], 'status' => 'queued',
    ]);

    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    expect($row->refresh()->status)->toBe('failed')
        ->and($row->last_error)->toBe('sms_off');
    Http::assertNothingSent();
});

it('sends the household\'s notice by SMS to the number on their file', function () {
    Http::fake(['*mtnsyr.com*' => Http::response('OK 12345', 200)]);
    smsOn();

    $family = userWithRole('beneficiary');
    familyOf(Region::factory()->create(), attributes: ['user_id' => $family->id, 'phone_encrypted' => '+963 944 555 666']);

    disbursementNoticeTo($family);
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row = smsRow();
    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('sent')
        ->and($row->provider_reply)->toBe('OK 12345')
        // The row names the account; the number is looked up when sending.
        ->and(json_encode($row->getAttributes()))->not->toContain('944555666');

    Http::assertSent(function (Request $request) {
        $text = app(NotificationService::class)->render(smsRow())['body'];

        return str_starts_with($request->url(), 'https://services.mtnsyr.com:7443/General/MTNSERVICES/ConcatenatedSender.aspx?')
            && $request['User'] === 'sanabel-test'
            && $request['Pass'] === FAKE_SMS_PASS
            && $request['From'] === 'Sanabel'
            && $request['Gsm'] === '963944555666'
            && $request['Msg'] === MtnSms::hex($text)
            && (string) $request['Lang'] === '0';
    });
    Http::assertSentCount(1);
});

it('sends no SMS for a notice the list does not name, or to a recipient with no Syrian mobile', function () {
    Http::fake();
    smsOn();

    app(NotificationService::class)->send(phoneUser()->id, 'donation_verified', ['ref' => 'D-1']);
    disbursementNoticeTo(userWithRole('donor'));
    disbursementNoticeTo(phoneUser('+962791234567'));

    expect(smsRow())->toBeNull();
    Http::assertNothingSent();
});

it('refuses a text over the limit without calling the gateway', function () {
    Http::fake();
    smsOn();
    // T-480 — the template's own row decides which notices go by SMS.
    NotificationTemplate::query()->where('key', 'donation_rejected')->update(['channels' => json_encode(['in_app', 'email', 'sms'])]);

    app(NotificationService::class)->send(phoneUser()->id, 'donation_rejected', [
        'ref' => 'D-1', 'reason' => str_repeat('سبب طويل ', 30),
    ]);
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row = smsRow();
    expect($row->status)->toBe('failed')
        ->and($row->last_error)->toBe('too_long')
        ->and($row->next_attempt_at)->toBeNull();
    Http::assertNothingSent();

    // The two limits, to the character.
    $sms = app(MtnSms::class);
    expect($sms->send('963933123456', str_repeat('ب', 202))['error'])->toBe('too_long')
        ->and($sms->send('963933123456', str_repeat('b', 460))['error'])->toBe('too_long');
    Http::assertNothingSent();

    Http::fake(['*' => Http::response('OK', 200)]);
    expect($sms->send('963933123456', str_repeat('ب', 201))['sent'])->toBeTrue()
        ->and($sms->send('963933123456', str_repeat('b', 459))['sent'])->toBeTrue();
});

it('renders every notice listed for SMS by default within the limit', function () {
    // Realistic values at the long end of what each placeholder carries.
    $values = [
        'file_number' => 'SWA-12345',
        'amount' => number_format(12_500_000).' '.Money::short('SYP'),
        'ref' => 'DO-2026-000123',
        'reference_no' => 'CMP-2026-000123',
        'id' => '123456',
        'count' => '999',
        'period' => '2026-12',
        'due_date' => '2026-12-31',
        'expires_at' => '2026-12-31 23:59',
        'reason' => 'لم يطابق رقم العملية كشف الحساب',
    ];

    // T-480 — the templates whose rows send them by SMS out of the box.
    $defaults = NotificationTemplate::query()->get()
        ->filter(fn (NotificationTemplate $template) => in_array('sms', $template->channels, true) && ! $template->byGiver())
        ->pluck('key')->all();
    expect($defaults)->not->toBeEmpty();

    foreach ($defaults as $key) {
        $text = app(NotificationService::class)->render(new AppNotification([
            'template_key' => $key, 'payload_json' => $values,
        ]))['body'];

        expect($text)->not->toMatch('/:[a-z_]+/', $key.' left a placeholder unfilled')
            ->and(MtnSms::tooLong($text))->toBeFalse($key.' is '.MtnSms::length($text).' characters');
    }
});

it('sends a refused send through the retry policy, keeping the start of the reply', function () {
    $reply = 'ERROR 17: invalid sender name or account blocked, please contact MTN support desk';
    Http::fake(['*' => Http::response($reply, 500)]);
    smsOn();

    disbursementNoticeTo(phoneUser());
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row = smsRow();
    expect($row->status)->toBe('retrying')
        ->and($row->attempts)->toBe(1)
        ->and($row->last_error)->toBe('http_500')
        ->and($row->provider_reply)->toBe(mb_substr($reply, 0, 64))
        ->and($row->next_attempt_at->equalTo(now()->addMinutes(10)))->toBeTrue();
});

it('never lets the password reach the row, a log or the reply it keeps', function () {
    Log::spy();
    smsOn();
    $url = 'https://services.mtnsyr.com:7443/General/MTNSERVICES/ConcatenatedSender.aspx?User=sanabel-test&Pass='.FAKE_SMS_PASS;

    // The client throws, with the whole address in its message; then the
    // gateway echoes the request back.
    Http::fake(['*' => Http::sequence()
        ->pushFailedConnection('cURL error 7: Failed to connect for '.$url)
        ->push('Bad request: '.$url, 400)]);
    disbursementNoticeTo(phoneUser());
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row = smsRow();
    expect($row->status)->toBe('retrying')
        ->and($row->last_error)->toBe('ConnectionException')
        ->and(json_encode($row->getAttributes()))->not->toContain(FAKE_SMS_PASS);

    $row->forceFill(['next_attempt_at' => now()->subMinute()])->save();
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row->refresh();
    expect($row->last_error)->toBe('http_400')
        ->and($row->provider_reply)->toContain('Bad request')
        ->and(json_encode($row->getAttributes()))->not->toContain(FAKE_SMS_PASS)
        ->and(MtnSms::clean('x '.urlencode(FAKE_SMS_PASS).' y'))->not->toContain(FAKE_SMS_PASS);

    // A password with characters an HTML page or a query string rewrites.
    config()->set('services.mtn_sms.pass', 'a&b<c d');
    foreach (['a&b<c d', 'a%26b%3Cc+d', 'a%26b%3Cc%20d', 'a&amp;b&lt;c d', 'a%26b%3Cc+d'] as $echoed) {
        expect(MtnSms::clean('echo '.$echoed.' end'))->toBe('echo *** end');
    }

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('log');
});

it('does not follow a redirect with the password in the address', function () {
    smsOn();
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://elsewhere.example/']), 'elsewhere.example/*' => Http::response('caught', 200)]);

    $result = app(MtnSms::class)->send('963933123456', 'رسالة');

    expect($result['sent'])->toBeFalse()->and($result['error'])->toBe('http_302')
        // T-454 — it says where it pointed.
        ->and($result['reply'])->toStartWith('Location: http://elsewhere.example/');
    Http::assertSentCount(1);
});

it('follows one redirect that stays on the gateway over https, and only one', function () {
    // T-454 — the live gateway answered 302.
    smsOn();
    $gateway = 'https://services.mtnsyr.com:7443';
    // The address as it was first written, which the gateway moves.
    config()->set('services.mtn_sms.url', $gateway.'/general/MTNSERVICES/ConcatenatedSender.aspx');
    Http::fake([
        $gateway.'/general/MTNSERVICES/ConcatenatedSender.aspx*' => Http::response('', 302, ['Location' => '/General/MTNServices/ConcatenatedSender.aspx']),
        $gateway.'/General/MTNServices/ConcatenatedSender.aspx*' => Http::response('Result=1', 200),
    ]);

    $result = app(MtnSms::class)->send('963933123456', 'رسالة');

    expect($result['sent'])->toBeTrue()->and($result['reply'])->toBe('Result=1');
    Http::assertSentCount(2);
    // The second request carries the same text to the same number.
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), $gateway.'/General/')
        && $request['Gsm'] === '963933123456' && $request['Msg'] === MtnSms::hex('رسالة'));

});

it('tells a second redirect without following it, and never shows its query string', function () {
    smsOn();
    $gateway = 'https://services.mtnsyr.com:7443';
    Http::fake([
        '*' => Http::sequence()
            ->push('', 302, ['Location' => $gateway.'/a.aspx?User=sanabel-test&Pass='.FAKE_SMS_PASS])
            ->push('', 302, ['Location' => $gateway.'/b.aspx?Pass='.FAKE_SMS_PASS]),
    ]);

    $result = app(MtnSms::class)->send('963933123456', 'رسالة');

    expect($result['sent'])->toBeFalse()
        ->and($result['error'])->toBe('http_302')
        ->and($result['reply'])->toStartWith('Location: '.$gateway.'/b.aspx')
        ->and($result['reply'])->not->toContain(FAKE_SMS_PASS)
        ->and($result['reply'])->not->toContain('?');
});

it('follows no redirect off the gateway: another host, another port, or plain http', function () {
    foreach ([
        'https://elsewhere.example/x.aspx',
        'https://services.mtnsyr.com/x.aspx',
        'http://services.mtnsyr.com:7443/x.aspx',
        '//services.mtnsyr.com:7443/x.aspx',
        'https://user:pw@services.mtnsyr.com:7443/x.aspx',
    ] as $location) {
        expect(MtnSms::onTheGateway($location))->toBeNull($location);
    }

    expect(MtnSms::onTheGateway('/x.aspx'))->toBe('https://services.mtnsyr.com:7443/x.aspx')
        ->and(MtnSms::onTheGateway('https://SERVICES.mtnsyr.com:7443/x.aspx?a=1'))->toBe('https://SERVICES.mtnsyr.com:7443/x.aspx?a=1');
});

function smsSettingsAs(User $user)
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    return Livewire::actingAs($user)->test(ManageSettings::class);
}

it('sends a test text from the settings screen and shows the status and the gateway\'s reply', function () {
    $reply = '<html><body>Result=1 ; MsgID=99887766 ; echo Pass='.FAKE_SMS_PASS.'</body></html>';
    Http::fake(['*' => Http::response($reply, 200)]);

    $page = smsSettingsAs(userWithRole('admin'))
        ->callFormComponentAction('smsTestAction', 'smsTest', ['number' => '0933123456'])
        ->assertHasNoFormComponentActionErrors();

    Http::assertSent(fn (Request $request) => $request['Gsm'] === '963933123456'
        && (string) $request['Lang'] === '0'
        && $request['Msg'] === MtnSms::hex(__('sanabel.sms.test_text')));

    $tray = new NotificationTray;
    $tray->mount();
    $shown = $tray->notifications->sole();

    expect($shown->getTitle())->toBe(__('sanabel.sms.test_sent'))
        ->and($shown->getBody())->toContain('200')
        ->toContain('Result=1 ; MsgID=99887766')
        // Shown as text, not drawn as markup.
        ->toContain('&lt;html&gt;')
        ->not->toContain(FAKE_SMS_PASS)
        ->and($page->html())->not->toContain(FAKE_SMS_PASS);

    // Audited: that a test was sent and how it went, not to whom.
    $audit = AuditLog::query()->where('action', 'sms_test_sent')->sole();
    expect($audit->after_json)->toMatchArray(['sent' => true, 'http_status' => 200])
        ->and(json_encode($audit->getAttributes()))->not->toContain('933123456')
        ->not->toContain(FAKE_SMS_PASS);

    // The test row is nobody's notification.
    expect(AppNotification::query()->where('channel', 'sms')->exists())->toBeFalse();
});

it('keeps the test send to those who may edit the configuration, and to a configured server', function () {
    Http::fake();

    $this->actingAs(userWithRole('accountant'));
    expect(ManageSettings::canAccess())->toBeFalse();

    config()->set('services.mtn_sms.pass', null);
    smsSettingsAs(userWithRole('admin'))
        ->callFormComponentAction('smsTestAction', 'smsTest', ['number' => '0933123456'])
        ->assertNotified(__('sanabel.sms.not_configured'));

    Http::assertNothingSent();
    expect(AuditLog::query()->where('action', 'sms_test_sent')->exists())->toBeFalse();
});

it('keeps no telephone number from the gateway\'s answer', function () {
    // T-456 — the live gateway answers a delivered text with the number itself.
    smsOn();
    Http::fake(['*' => Http::sequence()
        ->push('963933123456', 200)
        ->push('0933123456 ok', 200)]);

    $result = app(MtnSms::class)->send('963933123456', 'رسالة');

    expect($result['sent'])->toBeTrue()->and($result['reply'])->toBe('***');

    expect(app(MtnSms::class)->send('963933123456', 'رسالة')['reply'])->toBe('*** ok');
});
