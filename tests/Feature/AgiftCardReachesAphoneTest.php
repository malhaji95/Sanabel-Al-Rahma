<?php

/*
 | T-469 — «نعتمد إضافة رابط البطاقة ضمن الإشعار الذي يصل للمهدي، وبالنسبة
 | للمتبرع بدون حساب يتم إرسال رابط البطاقة لجواله بعد تأكيد التبرع، دون
 | إلزامه بإنشاء حساب. ونحتاج إضافة خيار اختياري لإرسال البطاقة مباشرة
 | للمهدى إليه برسالة قصيرة، مع الإبقاء على إمكانية تحميل البطاقة ومشاركتها
 | عبر واتساب», 15 December.
 |
 | The gateway is never called from here: every request is faked, and the
 | credentials are made up for the test.
 */

use App\Filament\Resources\AppNotificationResource\Pages\ListAppNotifications;
use App\Livewire\GiveAgift;
use App\Models\AppNotification;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\Gift;
use App\Models\GiftCard;
use App\Models\NotificationTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Services\DonationService;
use App\Services\GiftService;
use App\Services\MtnSms;
use App\Services\NotificationService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    config()->set('services.mtn_sms.user', 'sanabel-test');
    config()->set('services.mtn_sms.pass', 'pw-T469-xyz');
    config()->set('services.mtn_sms.from', 'Sanabel');
    Setting::put('sms_enabled', true);
    Setting::put('platform_wallet', ['number' => '0999111222', 'holder' => 'سنابل الوفاء']);
    Http::preventStrayRequests();
    // The gateway accepts, unless a test says it answers otherwise.
    $this->gatewayStatus = 200;
    Http::fake(fn () => Http::response('OK', test()->gatewayStatus));
    $this->design = GiftCard::factory()->create();
    $this->verifier = userWithRole('finance');
});

function t469Card(array $overrides = []): array
{
    return array_merge([
        'kind' => 'general',
        'campaign_id' => null,
        'gift_card_id' => test()->design->id,
        'giver_name_ar' => 'أبو محمد',
        'recipient_name_ar' => 'أم خالد',
        'recipient_country_code' => '+963',
        'recipient_phone' => '0912345678',
        'amount' => 125000,
        'show_amount' => true,
        'sms_to_recipient' => false,
        'schedule' => false,
        'send_at' => null,
    ], $overrides);
}

/** A guest's gift through the form, as the page records it. */
function t469GuestGives(array $card = [], string $phone = '0933123456', string $ref = 'T469-GUEST'): Donation
{
    Livewire::test(GiveAgift::class)
        ->set('cards', [t469Card($card)])
        ->set('name', 'زائر كريم')
        ->set('phone', $phone)
        ->set('transactionRef', $ref)
        ->call('record')
        ->assertHasNoErrors();

    return Donation::where('transaction_ref', $ref)->firstOrFail();
}

/** What a faked request carried as its text, read back from UTF-16BE hex. */
function t469Text(Request $request): string
{
    return mb_convert_encoding((string) hex2bin((string) $request['Msg']), 'UTF-8', 'UTF-16BE');
}

function t469Url(Gift $gift): string
{
    return route('gift.card', ['token' => $gift->token]);
}

it('puts the card’s link in the giver’s notice, in-app, by email and by SMS where the settings say', function () {
    // T-480 — the template's own row decides whether a giver with an account gets it by SMS.
    NotificationTemplate::query()->where('key', 'gift_card_ready')->sole()->update(['channels' => ['in_app', 'email', 'sms']]);
    $user = userWithRole('donor', ['phone_encrypted' => '0944555666']);
    $donor = Donor::factory()->create(['user_id' => $user->id]);
    $donation = Donation::factory()->create(['donor_id' => $donor->id, 'amount' => 125000, 'status' => 'pending', 'route' => 'platform']);
    $gift = app(GiftService::class)->attach($donation, [t469Card()])->first();

    app(DonationService::class)->verify($donation, $this->verifier->id);

    $rows = AppNotification::where('template_key', 'gift_card_ready')->get()->keyBy('channel');
    $render = fn (string $channel) => app(NotificationService::class)->render($rows[$channel]);

    expect($rows->keys()->sort()->values()->all())->toBe(['email', 'in_app', 'sms'])
        ->and($render('in_app')['body'])->toContain(t469Url($gift))
        ->and($render('email')['body'])->toContain(t469Url($gift))
        ->and($render('email')['url'])->toBe(t469Url($gift));

    // The giver's inbox opens the card from the notice.
    $this->actingAs($user)->get(route('portal.notifications'))
        ->assertSee(t469Url($gift), false)
        ->assertSee(__('sanabel.inbox.open_link'));

    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request['Gsm'] === '963944555666'
        && str_contains(t469Text($request), t469Url($gift)));
});

it('sends a guest giver the card’s link by SMS, without making them an account', function () {
    $users = User::count();
    $donation = t469GuestGives();
    $gift = Gift::firstOrFail();

    // Nothing about the card before the transfer is verified.
    expect(AppNotification::whereNotNull('gift_id')->count())->toBe(0);

    app(DonationService::class)->verify($donation, $this->verifier->id);

    $row = AppNotification::whereNotNull('gift_id')->sole();

    expect(User::count())->toBe($users)
        ->and($row->channel)->toBe('sms')
        ->and($row->recipient_id)->toBeNull()
        ->and($row->gift_id)->toBe($gift->id)
        ->and($row->payload_json)->toBe(['url' => t469Url($gift)])
        // Rule 10 — the giver's number is nowhere on the row.
        ->and(json_encode(DB::table('app_notifications')->where('id', $row->id)->first()))->not->toContain('933123456');

    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request['Gsm'] === '963933123456'
        && str_contains(t469Text($request), t469Url($gift)));
    expect($row->refresh()->status)->toBe('sent');
});

it('sends the recipient the card only when ticked, only after verification, and only once', function () {
    $donation = t469GuestGives(['sms_to_recipient' => true]);
    $gift = Gift::firstOrFail();
    $toRecipient = fn () => AppNotification::where('template_key', 'gift_card_to_recipient');

    expect($gift->sms_to_recipient)->toBeTrue()
        ->and($toRecipient()->count())->toBe(0);

    app(DonationService::class)->verify($donation, $this->verifier->id);

    // The verification, the scheduler and a second call all reach it.
    app(GiftService::class)->issueDue($donation);
    $this->artisan('sanabel:issue-gifts')->assertSuccessful();

    expect($toRecipient()->count())->toBe(1);

    $this->artisan('sanabel:send-notifications')->assertSuccessful();
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    Http::assertSent(function (Request $request) use ($gift) {
        $text = t469Text($request);

        return $request['Gsm'] === '963912345678'
            && str_contains($text, 'أبو محمد')
            && str_contains($text, t469Url($gift))
            // Never the amount, in either spelling.
            && ! str_contains($text, '125')
            && ! str_contains($text, '١٢٥');
    });
    // One to the giver, one to the recipient.
    Http::assertSentCount(2);

    // A card nobody ticked sends the recipient nothing.
    $other = t469GuestGives(['sms_to_recipient' => false], '0933777888', 'T469-UNTICKED');
    app(DonationService::class)->verify($other, $this->verifier->id);

    expect($toRecipient()->count())->toBe(1);
});

it('sends nothing to a number that is not a Syrian mobile, and the form says why', function () {
    Livewire::test(GiveAgift::class)
        ->set('cards', [t469Card([
            'sms_to_recipient' => true,
            'recipient_country_code' => '+962',
            'recipient_phone' => '0791234567',
        ])])
        ->set('name', 'زائر كريم')
        ->set('phone', '0933123456')
        ->set('transactionRef', 'T469-JORDAN')
        ->call('record')
        ->assertHasErrors('cards.0.sms_to_recipient')
        ->assertSee(__('sanabel.gift.sms_syrian_only'));

    expect(Donation::count())->toBe(0)
        ->and(GiftService::recipientTakesSms('+962', '0791234567'))->toBeFalse()
        ->and(GiftService::recipientTakesSms('+963', '0912345678'))->toBeTrue();
});

it('sends no SMS and offers no choice while the gateway is off', function () {
    Setting::put('sms_enabled', false);

    Livewire::test(GiveAgift::class)
        ->assertDontSee(__('sanabel.gift.sms_to_recipient'))
        ->assertSee(__('sanabel.gift.issued_after_verification_guest'));

    // A tick sent anyway is not kept, and neither giver nor recipient is texted.
    $donation = t469GuestGives(['sms_to_recipient' => true]);
    app(DonationService::class)->verify($donation, $this->verifier->id);

    expect(Gift::firstOrFail()->sms_to_recipient)->toBeFalse()
        ->and(AppNotification::where('channel', 'sms')->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('tells each giver on the form how the card will reach them', function () {
    Livewire::test(GiveAgift::class)
        ->assertSee(__('sanabel.gift.sms_to_recipient'))
        ->assertSee(__('sanabel.gift.sms_to_recipient_help'))
        ->assertSee(__('sanabel.gift.issued_after_verification_guest_sms'));

    $user = userWithRole('donor');
    Donor::factory()->create(['user_id' => $user->id]);

    Livewire::actingAs($user)->test(GiveAgift::class)
        ->assertSee(__('sanabel.gift.issued_after_verification'));
});

it('keeps every text within one message, the link included, on a long host and a long name', function () {
    URL::forceRootUrl('https://phpstack-1234567-5678901.cloudwaysapps.com');
    // T-480 — a giver with no account is sent the link by SMS whatever the template's SMS box says.
    expect(NotificationTemplate::query()->where('key', 'gift_card_ready')->sole()->channels)->not->toContain('sms');

    $donation = t469GuestGives([
        'sms_to_recipient' => true,
        'giver_name_ar' => str_repeat('عبد الرحمن ', 17),
    ]);
    app(DonationService::class)->verify($donation, $this->verifier->id);
    $gift = Gift::firstOrFail();

    expect(AppNotification::where('channel', 'sms')->pluck('template_key')->sort()->values()->all())
        ->toBe(['gift_card_ready', 'gift_card_to_recipient']);

    foreach (AppNotification::where('channel', 'sms')->get() as $row) {
        $text = app(NotificationService::class)->render($row)['body'];

        expect(MtnSms::length($text))->toBeLessThanOrEqual(MtnSms::ARABIC_LIMIT)
            ->and($text)->toContain(t469Url($gift));
    }

    $toRecipient = app(NotificationService::class)->render(
        AppNotification::where('template_key', 'gift_card_to_recipient')->sole()
    )['body'];

    // The name is cut to fit and says so.
    expect($toRecipient)->toContain('عبد الرحمن')->toContain('…');
});

it('shows a failed send to a giver with no account on the failed-notifications screen', function () {
    $this->gatewayStatus = 503;

    $donation = t469GuestGives();
    app(DonationService::class)->verify($donation, $this->verifier->id);
    $this->artisan('sanabel:send-notifications')->assertSuccessful();

    $row = AppNotification::whereNotNull('gift_id')->sole();
    expect($row->status)->toBe('retrying');

    passTwoFactor();
    $this->actingAs(userWithRole('admin'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListAppNotifications::class)
        ->assertCanSeeTableRecords([$row])
        ->assertSee(__('sanabel.notification_delivery.gift_giver'));
});

it('tells a guest after the transfer only what will reach them', function () {
    Livewire::test(GiveAgift::class)
        ->set('cards', [t469Card()])->set('name', 'زائر')->set('phone', '0933123456')
        ->set('transactionRef', 'T469-NOTE-1')->call('record')
        ->assertSet('notice', __('sanabel.gift.recorded_guest_sms'));

    Livewire::test(GiveAgift::class)
        ->set('cards', [t469Card()])->set('name', 'زائر')->set('phone', '+44 7700 900123')
        ->set('transactionRef', 'T469-NOTE-2')->call('record')
        ->assertSet('notice', __('sanabel.gift.recorded_guest'));

    Setting::put('sms_enabled', false);
    Setting::forgetLoaded();

    Livewire::test(GiveAgift::class)
        ->set('cards', [t469Card()])->set('name', 'زائر')->set('phone', '0933123456')
        ->set('transactionRef', 'T469-NOTE-3')->call('record')
        ->assertSet('notice', __('sanabel.gift.recorded_guest'));

    expect(__('sanabel.gift.recorded_guest'))->not->toContain('إشعار')->not->toContain('رسالة');
});

it('gives a notice written before the link its card back from the token it kept', function () {
    $user = userWithRole('donor');
    $notice = AppNotification::create([
        'recipient_id' => $user->id,
        'channel' => 'in_app',
        'template_key' => 'gift_card_ready',
        'payload_json' => ['ref' => 'old-card-token'],
        'status' => 'sent',
    ]);

    $drawn = app(NotificationService::class)->render($notice);

    expect($drawn['url'])->toBe(route('gift.card', ['token' => 'old-card-token']))
        ->and($drawn['body'])->toContain(route('gift.card', ['token' => 'old-card-token']));
});
