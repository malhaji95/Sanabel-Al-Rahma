<?php

/*
 | T-480 — «نحتاج تأكيد إمكانية تعديل النصوص وتفعيل وإيقاف كل إشعار والتحكم
 | بقنوات إرساله من لوحة التحكم، والتأكد من الجاهزية البرمجية لربط WhatsApp
 | Business API مستقبلاً. بالنسبة للرسائل القصيرة، نعتمد MTN فقط», 15 December.
 |
 | The gateway is never called from here: every request is faked, and the
 | credentials are made up for the test.
 */

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\AppNotificationResource\Pages\ListAppNotifications;
use App\Filament\Resources\NotificationTemplateResource;
use App\Filament\Resources\NotificationTemplateResource\Pages\EditNotificationTemplate;
use App\Filament\Resources\NotificationTemplateResource\Pages\ListNotificationTemplates;
use App\Livewire\GiveAgift;
use App\Models\AppNotification;
use App\Models\Donation;
use App\Models\Gift;
use App\Models\GiftCard;
use App\Models\NotificationTemplate;
use App\Models\Setting;
use App\Services\DonationService;
use App\Services\Notifications\WhatsAppSender;
use App\Services\NotificationService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    config()->set('services.mtn_sms.user', 'sanabel-test');
    config()->set('services.mtn_sms.pass', 'pw-T480-xyz');
    config()->set('services.whatsapp.token', null);
    config()->set('services.whatsapp.phone_number_id', null);
    Setting::put('sms_enabled', true);
    Http::preventStrayRequests();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function t480Rows(string $key): array
{
    return AppNotification::query()->where('template_key', $key)->orderBy('channel')->pluck('channel')->all();
}

function t480Template(string $key): NotificationTemplate
{
    return NotificationTemplate::query()->where('key', $key)->sole();
}

it('gives every template a row that sends what was sent before, the SMS list included', function () {
    $keys = array_keys(NotificationTemplate::defaults());

    expect(NotificationTemplate::query()->pluck('key')->sort()->values()->all())->toBe(collect($keys)->sort()->values()->all())
        ->and(t480Template('disbursement_to_confirm')->channels)->toBe(['in_app', 'email', 'sms'])
        ->and(t480Template('donation_rejected')->channels)->toBe(['in_app', 'email'])
        // Review D2 — the card's notice follows the list like every other template.
        ->and(t480Template('gift_card_ready')->channels)->toBe(['in_app', 'email'])
        ->and(t480Template('gift_card_to_recipient')->channels)->toBe(['sms'])
        ->and(NotificationTemplate::query()->where('enabled', false)->count())->toBe(0);

    // The live server's own list is carried into the rows, and a second run changes nothing.
    $migration = require database_path('migrations/2026_12_15_220000_notification_templates_are_set_from_the_panel.php');
    Schema::drop('notification_templates');
    Setting::put('sms_types', ['donation_rejected', 'gift_card_ready']);
    $migration->up();
    $migration->up();

    expect(t480Template('donation_rejected')->channels)->toBe(['in_app', 'email', 'sms'])
        ->and(t480Template('gift_card_ready')->channels)->toBe(['in_app', 'email', 'sms'])
        ->and(t480Template('disbursement_to_confirm')->channels)->toBe(['in_app', 'email'])
        ->and(NotificationTemplate::query()->count())->toBe(count($keys));
});

it('sends nothing on any channel for a template switched off', function () {
    $family = userWithRole('donor', ['phone_encrypted' => '0933123456']);

    t480Template('disbursement_to_confirm')->update(['enabled' => false]);
    app(NotificationService::class)->send($family->id, 'disbursement_to_confirm', ['file_number' => 'SWA-1', 'amount' => '5']);

    expect(t480Rows('disbursement_to_confirm'))->toBe([]);

    t480Template('disbursement_to_confirm')->update(['enabled' => true]);
    app(NotificationService::class)->send($family->id, 'disbursement_to_confirm', ['file_number' => 'SWA-1', 'amount' => '5']);

    expect(t480Rows('disbursement_to_confirm'))->toBe(['email', 'in_app', 'sms']);
});

it('leaves out a channel the template is not sent on, even where the caller names it', function () {
    $donor = userWithRole('donor', ['phone_encrypted' => '0933123456']);

    t480Template('donation_verified')->update(['channels' => ['in_app']]);
    app(NotificationService::class)->send($donor->id, 'donation_verified', ['ref' => 'D-1'], ['in_app', 'email', 'sms']);

    expect(t480Rows('donation_verified'))->toBe(['in_app']);

    // An SMS chosen on the template goes to a Syrian mobile without the caller asking.
    t480Template('donation_verified')->update(['channels' => ['email', 'sms']]);
    app(NotificationService::class)->send($donor->id, 'donation_verified', ['ref' => 'D-2']);

    expect(AppNotification::query()->where('payload_json->ref', 'D-2')->orderBy('channel')->pluck('channel')->all())->toBe(['email', 'sms']);
});

it('replaces the default text with the one set, placeholders filled the same way', function () {
    $donor = userWithRole('donor');
    t480Template('donation_rejected')->update([
        'subject' => 'لم نتمكن من مطابقة تبرعكم',
        'body' => 'التبرع :ref لم يُطابَق (:reason). تفاصيله في حسابكم: :url',
    ]);

    app(NotificationService::class)->send($donor->id, 'donation_rejected', ['ref' => 'D-9', 'reason' => 'رقم مختلف'], ['in_app']);
    $drawn = app(NotificationService::class)->render(AppNotification::query()->sole());

    expect($drawn['subject'])->toBe('لم نتمكن من مطابقة تبرعكم')
        ->and($drawn['body'])->toBe('التبرع D-9 لم يُطابَق (رقم مختلف). تفاصيله في حسابكم: '.route('login'));
});

it('keeps a security alert on, in-app, whatever its row says', function () {
    $admin = userWithRole('admin');
    NotificationTemplate::query()->where('key', 'security_alert')->update(['enabled' => false, 'channels' => json_encode([])]);

    app(NotificationService::class)->send($admin->id, 'security_alert', ['ref' => 'User.updated', 'id' => 7]);

    expect(t480Rows('security_alert'))->toBe(['in_app'])
        ->and(NotificationTemplate::MANDATORY)->toBe(['security_alert', 'unusual_national_id_searches', 'unusual_new_files']);
});

it('writes nothing for WhatsApp while no provider is connected', function () {
    $donor = userWithRole('donor', ['phone_encrypted' => '0933123456']);
    t480Template('donation_verified')->update(['channels' => ['in_app', 'whatsapp']]);

    app(NotificationService::class)->send($donor->id, 'donation_verified', ['ref' => 'D-1'], ['in_app', 'whatsapp']);

    expect(t480Rows('donation_verified'))->toBe(['in_app'])
        ->and(NotificationService::SENDERS)->toHaveKeys(['in_app', 'email', 'sms', 'whatsapp']);
    Http::assertNothingSent();

    Livewire::actingAs(userWithRole('admin'))
        ->test(EditNotificationTemplate::class, ['record' => t480Template('donation_verified')->getKey()])
        ->assertSee(__('sanabel.notification_templates.not_connected'));
});

it('lets the settings keepers edit a text, refusing unknown or missing placeholders and an SMS too long', function () {
    $admin = userWithRole('admin');
    $gift = t480Template('gift_card_ready');

    $edit = fn () => Livewire::actingAs($admin)->test(EditNotificationTemplate::class, ['record' => $gift->getKey()]);

    $edit()->assertFormSet(['body' => __('notifications.gift_card_ready.body')])
        ->fillForm(['body' => 'بطاقتكم جاهزة :url باسم :giver_name'])
        ->call('save')
        ->assertHasFormErrors(['body']);

    $edit()->fillForm(['body' => 'بطاقتكم جاهزة، تجدونها في حسابكم.'])
        ->call('save')
        ->assertHasFormErrors(['body']);

    $edit()->fillForm(['body' => str_repeat('نص طويل ', 25).':url', 'channels' => ['in_app', 'sms']])
        ->call('save')
        ->assertHasFormErrors(['body']);

    $edit()->fillForm(['subject' => 'بطاقة :ref'])
        ->call('save')
        ->assertHasFormErrors(['subject']);

    $edit()->fillForm(['body' => 'بطاقة إهدائكم جاهزة: :url', 'channels' => ['in_app', 'sms']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($gift->refresh()->body)->toBe('بطاقة إهدائكم جاهزة: :url')
        ->and($gift->subject)->toBeNull()
        ->and($gift->channels)->toBe(['in_app', 'sms']);

    $edit()->callAction('restoreDefault');

    expect($gift->refresh()->body)->toBeNull()
        ->and($gift->channels)->toBe(['in_app', 'sms']);
});

it('cannot switch a security template off from the screen', function () {
    $alert = t480Template('security_alert');

    $edit = fn () => Livewire::actingAs(userWithRole('admin'))
        ->test(EditNotificationTemplate::class, ['record' => $alert->getKey()]);

    $edit()->assertFormFieldIsDisabled('enabled')
        ->fillForm(['channels' => ['email']])
        ->call('save')
        ->assertHasFormErrors(['channels']);

    $edit()->fillForm(['enabled' => false, 'channels' => ['in_app', 'sms']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($alert->refresh()->enabled)->toBeTrue()
        ->and($alert->channels)->toBe(['in_app', 'sms']);
});

it('is the settings keepers’ screen, and the settings no longer hold an SMS list', function () {
    $admin = userWithRole('admin');

    Livewire::actingAs($admin)->test(ListNotificationTemplates::class)
        ->assertCanSeeTableRecords(NotificationTemplate::query()->limit(5)->get())
        ->assertSee(__('sanabel.notification_templates.recipients.disbursement_to_confirm'));

    $this->actingAs(userWithRole('accountant'))
        ->get(NotificationTemplateResource::getUrl('index', panel: 'admin'))
        ->assertForbidden();

    Livewire::actingAs($admin)->test(ManageSettings::class)
        ->assertFormFieldDoesNotExist('sms_types');
});

/*
 | Review of T-480.
 */

function t480Card(array $overrides = []): array
{
    return array_merge([
        'kind' => 'general',
        'campaign_id' => null,
        'gift_card_id' => GiftCard::query()->value('id') ?? GiftCard::factory()->create()->id,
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

/** A guest's gift through the form, verified; returns the notice the page gave. */
function t480GuestGives(string $ref, array $card = []): string
{
    Setting::put('platform_wallet', ['number' => '0999111222', 'holder' => 'سنابل الوفاء']);

    $page = Livewire::test(GiveAgift::class)
        ->set('cards', [t480Card($card)])
        ->set('name', 'زائر كريم')
        ->set('phone', '0933123456')
        ->set('transactionRef', $ref)
        ->call('record')
        ->assertHasNoErrors();

    app(DonationService::class)->verify(Donation::where('transaction_ref', $ref)->firstOrFail(), userWithRole('finance')->id);

    return (string) $page->get('notice');
}

it('offers the recipient tick and promises a guest an SMS only where the gift templates send them', function () {
    Setting::put('platform_wallet', ['number' => '0999111222', 'holder' => 'سنابل الوفاء']);
    GiftCard::factory()->create();

    Livewire::test(GiveAgift::class)
        ->assertSee(__('sanabel.gift.sms_to_recipient'))
        ->assertSee(__('sanabel.gift.issued_after_verification_guest_sms'));

    t480Template('gift_card_to_recipient')->update(['enabled' => false]);
    t480Template('gift_card_ready')->update(['enabled' => false]);

    Livewire::test(GiveAgift::class)
        ->assertDontSee(__('sanabel.gift.sms_to_recipient'))
        ->assertDontSee(__('sanabel.gift.issued_after_verification_guest_sms'))
        ->assertSee(__('sanabel.gift.issued_after_verification_guest'));

    // A tick that reaches the server anyway is not kept, and the guest is promised nothing.
    expect(t480GuestGives('T480-OFF', ['sms_to_recipient' => true]))->toBe(__('sanabel.gift.recorded_guest'))
        ->and(Gift::query()->sole()->sms_to_recipient)->toBeFalse()
        ->and(AppNotification::query()->whereNotNull('gift_id')->count())->toBe(0);
});

it('sends a giver with no account the card by SMS while the template is on, whatever its SMS box, and an account holder only by the box', function () {
    expect(t480Template('gift_card_ready')->channels)->not->toContain('sms');

    expect(t480GuestGives('T480-GUEST'))->toBe(__('sanabel.gift.recorded_guest_sms'));
    expect(AppNotification::query()->where('template_key', 'gift_card_ready')->whereNull('recipient_id')->pluck('channel')->all())->toBe(['sms']);

    // A giver with an account is sent it by SMS only where the box is ticked.
    $giver = userWithRole('donor', ['phone_encrypted' => '0944555666']);
    app(NotificationService::class)->send($giver->id, 'gift_card_ready', ['url' => 'https://example.test/c'], giftId: Gift::query()->value('id'));

    expect(AppNotification::query()->where('recipient_id', $giver->id)->orderBy('channel')->pluck('channel')->all())->toBe(['email', 'in_app']);

    Livewire::actingAs(userWithRole('admin'))
        ->test(EditNotificationTemplate::class, ['record' => t480Template('gift_card_ready')->getKey()])
        ->assertSee(__('sanabel.notification_templates.gift_card_ready_help'));
});

it('does not send a row queued before its template or its channel was switched off', function () {
    Http::fake();
    Mail::fake();
    $donor = userWithRole('donor', ['phone_encrypted' => '0933123456']);

    app(NotificationService::class)->send($donor->id, 'disbursement_to_confirm', ['file_number' => 'SWA-1', 'amount' => '5']);
    t480Template('disbursement_to_confirm')->update(['enabled' => false]);

    foreach (AppNotification::query()->where('template_key', 'disbursement_to_confirm')->get() as $row) {
        // T-481 — the in-app row is already in the inbox and is not refused
        // after the fact; the channels that send are.
        expect(app(NotificationService::class)->deliver($row))->toBe($row->channel === 'in_app');
    }

    expect(AppNotification::query()->where('template_key', 'disbursement_to_confirm')->where('channel', '!=', 'in_app')->pluck('last_error', 'status')->all())->toBe(['failed' => 'template_off'])
        ->and(AppNotification::query()->where('template_key', 'disbursement_to_confirm')->where('channel', 'in_app')->value('status'))->toBe('sent');
    Http::assertNothingSent();

    // A channel taken off: that row alone is stopped.
    app(NotificationService::class)->send($donor->id, 'donation_verified', ['ref' => 'D-7'], ['in_app', 'email']);
    t480Template('donation_verified')->update(['channels' => ['in_app']]);

    foreach (AppNotification::query()->where('template_key', 'donation_verified')->get() as $row) {
        app(NotificationService::class)->deliver($row);
    }

    expect(AppNotification::query()->where('template_key', 'donation_verified')->orderBy('channel')->get(['channel', 'status', 'last_error'])->toArray())
        ->toBe([
            ['channel' => 'email', 'status' => 'failed', 'last_error' => 'template_off'],
            ['channel' => 'in_app', 'status' => 'sent', 'last_error' => null],
        ]);

    // A mandatory alert goes, whatever its row says.
    $alert = AppNotification::create(['channel' => 'email', 'recipient_id' => $donor->id, 'template_key' => 'security_alert', 'payload_json' => ['ref' => 'User.updated'], 'status' => 'queued']);
    t480Template('security_alert')->update(['channels' => ['in_app']]);

    expect(app(NotificationService::class)->deliver($alert))->toBeTrue();

    passTwoFactor();
    Livewire::actingAs(userWithRole('admin'))->test(ListAppNotifications::class)
        ->assertSee(__('sanabel.notification_delivery.errors.template_off'));
});

it('reads each template once per request', function () {
    $donor = userWithRole('donor');
    NotificationTemplate::forget();
    DB::enableQueryLog();

    foreach (range(1, 5) as $i) {
        app(NotificationService::class)->send($donor->id, 'donation_verified', ['ref' => 'D-'.$i], ['in_app']);
    }

    foreach (AppNotification::query()->where('template_key', 'donation_verified')->get() as $row) {
        app(NotificationService::class)->render($row);
    }

    $reads = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'notification_templates'))->count();

    expect($reads)->toBe(1);

    // A change made in the request is read again.
    t480Template('donation_verified')->update(['subject' => 'تم التحقق']);
    expect(app(NotificationService::class)->render(AppNotification::query()->where('template_key', 'donation_verified')->first())['subject'])->toBe('تم التحقق');
});

it('holds a Latin text to the Arabic limit once its placeholders fill it with Arabic', function () {
    $body = str_repeat('Please review ', 15).':ref :reason :url';

    expect(t480Template('donation_rejected')->smsLimit($body))->toBe(201);

    Livewire::actingAs(userWithRole('admin'))
        ->test(EditNotificationTemplate::class, ['record' => t480Template('donation_rejected')->getKey()])
        ->fillForm(['body' => $body, 'channels' => ['in_app', 'sms']])
        ->call('save')
        ->assertHasFormErrors(['body']);
});

it('writes nothing for WhatsApp even with its account set, while its sender is not written', function () {
    config()->set('services.whatsapp.token', 'made-up-token');
    config()->set('services.whatsapp.phone_number_id', '123');
    $donor = userWithRole('donor', ['phone_encrypted' => '0933123456']);
    t480Template('donation_verified')->update(['channels' => ['in_app', 'whatsapp']]);

    app(NotificationService::class)->send($donor->id, 'donation_verified', ['ref' => 'D-1'], ['in_app', 'whatsapp']);

    expect(WhatsAppSender::configured())->toBeTrue()
        ->and(NotificationService::sender('whatsapp')->ready())->toBeFalse()
        ->and(t480Rows('donation_verified'))->toBe(['in_app']);
    Http::assertNothingSent();
});

it('refuses WhatsApp as a channel from the screen while it is not connected', function () {
    Livewire::actingAs(userWithRole('admin'))
        ->test(EditNotificationTemplate::class, ['record' => t480Template('donation_verified')->getKey()])
        ->fillForm(['channels' => ['in_app', 'whatsapp']])
        ->call('save')
        ->assertHasFormErrors(['channels']);

    expect(t480Template('donation_verified')->channels)->toBe(['in_app', 'email']);
});

it('makes a missing template row only for somebody who may change the rows', function () {
    t480Template('complaint_received')->delete();

    Livewire::actingAs(userWithRole('council'))->test(ListNotificationTemplates::class)->assertSuccessful();

    expect(NotificationTemplate::query()->where('key', 'complaint_received')->exists())->toBeFalse();

    Livewire::actingAs(userWithRole('admin'))->test(ListNotificationTemplates::class)->assertSuccessful();

    expect(NotificationTemplate::query()->where('key', 'complaint_received')->exists())->toBeTrue();
});

it('names a failed notice on the failures screen by the subject the association set', function () {
    $donor = userWithRole('donor');
    $row = AppNotification::create(['channel' => 'email', 'recipient_id' => $donor->id, 'template_key' => 'donation_rejected', 'payload_json' => ['ref' => 'D-1'], 'status' => 'failed', 'last_error' => 'TransportException']);
    t480Template('donation_rejected')->update(['subject' => 'لم نتمكن من مطابقة تبرعكم']);

    passTwoFactor();
    Livewire::actingAs(userWithRole('admin'))->test(ListAppNotifications::class)
        ->assertCanSeeTableRecords([$row])
        ->assertSee('لم نتمكن من مطابقة تبرعكم');
});
