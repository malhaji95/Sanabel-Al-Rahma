<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Beneficiary;
use App\Models\Gift;
use App\Models\NotificationTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Services\Notifications\ChannelSender;
use App\Services\Notifications\EmailSender;
use App\Services\Notifications\InAppSender;
use App\Services\Notifications\SmsSender;
use App\Services\Notifications\WhatsAppSender;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * In-app and email (docs/07-decisions.md), and since T-438 SMS for the
 * notices the settings list. Payloads carry a file number, a reference and a
 * link — never a name, ID, phone or wallet (rule 10). An SMS row holds no
 * number either: it is looked up from the recipient when the row is sent.
 *
 * T-480 — each template's row (NotificationTemplate) says whether it is sent
 * and on which channels, and may replace its text; each channel goes out
 * through its own sender.
 */
class NotificationService
{
    /** @var array<string, class-string<ChannelSender>> */
    public const SENDERS = [
        'in_app' => InAppSender::class,
        'email' => EmailSender::class,
        'sms' => SmsSender::class,
        'whatsapp' => WhatsAppSender::class,
    ];

    /**
     * Keys a notification payload is allowed to carry.
     *
     * T-224 — «تم تحويل لك مثلا مبلغ, كل فقير حسب المبلغ اللي له: ميت ألف,
     * خمسين ألف, ميتين ألف حسب المبلغ», 28 October, in the association's own
     * recording. T-141 had kept every figure out of these bodies, and that
     * was right for the five messages it was written for: they go to staff,
     * about other people's money, and a reference number is all a desk needs
     * to find the row.
     *
     * This one does not. It goes to the household about the household's own
     * transfer, and the association asked for the figure in it, because a
     * family cannot confirm a sum nobody told them.
     *
     * So the key is allowed and no message gains it by itself: a template
     * carries a figure only where its caller passes one, and the five staff
     * messages pass none.
     */
    private const SAFE_KEYS = [
        'ref', 'reason', 'file_number', 'period', 'due_date', 'expires_at', 'reference_no', 'id',
        'amount',
        // T-429 — a number of rows, nothing about any of them.
        'count',
        // T-469 — the address of a gift card: its token, nothing personal.
        'url',
        // T-484 — «يستلم نيابة عن القاصرين», or nothing.
        'on_behalf',
        // T-486 — an ambassador's level, by its name: silver, gold, platinum.
        'level',
    ];

    /**
     * T-469 — `$giftId` ties the rows to one gift card. With no recipient
     * the rows are addressed through it alone (a giver with no account, or
     * the person the card is for), and only the channels the caller names
     * are written; the number is read from the gift when the row is sent.
     */
    public function send(?int $recipientId, string $templateKey, array $payload = [], array $channels = ['in_app', 'email'], ?int $giftId = null): void
    {
        if (! $recipientId && ! $giftId) {
            return;
        }

        /*
         | T-480 — the association's switch for the template. A template with
         | no row yet (added to the language file since) is sent as callers
         | ask, on in-app and email, until its row is made on the screen.
         */
        $template = NotificationTemplate::for($templateKey);

        if ($template && ! $template->sends()) {
            return;
        }

        $safe = array_intersect_key($payload, array_flip(self::SAFE_KEYS));

        /*
         | T-438 — a notice whose template goes by SMS also goes by SMS, to a
         | recipient with a Syrian mobile number, while the channel is on.
         | The template decides, whatever channels the caller named. T-480 —
         | WhatsApp the same way, once a provider is connected.
         */
        if ($recipientId && $template) {
            $recipient = null;

            foreach (['sms', 'whatsapp'] as $extra) {
                if (in_array($extra, $channels, true) || ! $template->allows($extra) || ! self::sender($extra)->ready()) {
                    continue;
                }

                $recipient ??= User::query()->find($recipientId);

                if ($recipient && ($extra === 'sms' ? $this->smsNumberFor($recipient) : $this->phoneOf($recipient)) !== null) {
                    $channels[] = $extra;
                }
            }
        }

        foreach (array_unique($channels) as $channel) {
            /*
             | T-480 — a channel the template is not sent on is not written,
             | even where the caller names it; nor one this server cannot
             | send on (WhatsApp, until a provider is connected). A row
             | addressed through a gift alone goes to somebody with no account.
             */
            if (! isset(self::SENDERS[$channel])
                || ($template && ! $template->carries($channel, ! $recipientId))
                || ! self::sender($channel)->ready()) {
                continue;
            }

            AppNotification::create([
                'channel' => $channel,
                'recipient_id' => $recipientId ?: null,
                'gift_id' => $giftId,
                'template_key' => $templateKey,
                'payload_json' => $safe,
                'status' => 'queued',
            ]);
        }
    }

    /**
     * T-481 — a notice addressed to a family.
     *
     * A family with an active account hears it there, as any account does.
     * A family with none — never activated, or switched off — used to hear
     * nothing, because there was nobody to address. It now gets one SMS
     * row addressed to the file, while the template is on and goes by SMS,
     * MTN is on, and the file's phone is a Syrian mobile. The number is read
     * again when the row is sent and never written on it (rule 10).
     *
     * `$event` names what the message is about (a transfer, a request, a
     * complaint): the unique index on the row and the insert that yields to
     * it keep a repeated step from texting the family twice about one thing.
     */
    public function toFamily(?Beneficiary $file, string $templateKey, array $payload, string $event): void
    {
        if (! $file) {
            return;
        }

        $account = $file->user_id ? User::query()->find($file->user_id) : null;

        if ($account?->is_active) {
            $this->send($account->getKey(), $templateKey, $payload);

            return;
        }

        $template = NotificationTemplate::for($templateKey);

        if (! $template || ! $template->sends() || ! $template->allows('sms')
            || ! MtnSms::enabled() || $this->smsNumberForFile($file) === null) {
            return;
        }

        AppNotification::query()->insertOrIgnore([
            'channel' => 'sms',
            'recipient_id' => null,
            'beneficiary_id' => $file->getKey(),
            'event_ref' => $event,
            'template_key' => $templateKey,
            'payload_json' => json_encode(array_intersect_key($payload, array_flip(self::SAFE_KEYS)), JSON_UNESCAPED_UNICODE),
            'status' => 'queued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function sender(string $channel): ChannelSender
    {
        return app(self::SENDERS[$channel]);
    }

    /**
     * Sends one row, and records what happened to it.
     *
     * T-425 — «فشل الإرسال يظهر ويعاد حسب سياسة Retry». A refused send used
     * to throw out of the command, stopping the rest of the batch and leaving
     * the row `queued` to be tried every minute with nothing written down.
     *
     * Now a refusal is counted on the row, with the kind of error only and a
     * time to try again: the wait grows with each try, and once the policy's
     * tries are spent the row is `failed` and waits for a person. Nothing is
     * reported or logged, because a transport's message names the address it
     * refused (rule 10).
     */
    public function deliver(AppNotification $notification): bool
    {
        /*
         | T-429 — the row is taken before it is sent. The scheduler and the
         | «retry now» button could both hold the same row and both send it:
         | two messages about one sum of money. The try is counted first, in
         | one UPDATE that matches only the count this caller loaded, so of
         | two callers holding the same copy exactly one moves it and sends;
         | the other moves nothing and leaves the row alone.
         |
         | The same UPDATE takes a lease. A caller that loads the row after it
         | was taken, while the mail server is still answering, sees the new
         | count and would match it; the lease is what stops it. The outcome
         | write gives the lease back, and a sender that died mid-send leaves
         | it to run out.
         */
        // T-429, third round — a lease of none, or less, is no lease at all.
        $lease = max(1, (int) Setting::value('notification_send_lease_minutes', config('sanabel.setting_defaults.notification_send_lease_minutes')));

        $claimed = AppNotification::query()
            ->whereKey($notification->getKey())
            ->where('attempts', (int) $notification->attempts)
            ->whereIn('status', ['queued', 'retrying', 'failed'])
            ->where(fn ($q) => $q->whereNull('sending_until')->orWhere('sending_until', '<', now()))
            ->update([
                'attempts' => DB::raw('attempts + 1'),
                'sending_until' => now()->addMinutes($lease),
            ]);

        if ($claimed === 0) {
            return false;
        }

        $notification = AppNotification::query()->with(['recipient', 'gift', 'beneficiary'])->findOrFail($notification->getKey());
        $attempts = $notification->attempts;

        if (! isset(self::SENDERS[$notification->channel])) {
            return $this->refused($notification, $attempts, 'unknown_channel', final: true);
        }

        /*
         | T-480 — a row written before its template, or its channel, was
         | switched off is not sent: the switch is the association's word
         | that the notice should stop, and a row waiting for a retry would
         | otherwise go out after it. Refused for good, with the reason on
         | the failures screen. The mandatory alerts are sent whatever.
         |
         | T-481 — on the channels that send. An in-app row is the notice
         | itself, already in its reader's inbox: it is not refused after
         | the fact.
         */
        $template = NotificationTemplate::for((string) $notification->template_key);

        if ($template && ! $template->mandatory() && $notification->channel !== 'in_app'
            && (! $template->sends() || ! $template->carries($notification->channel, $notification->recipient_id === null))) {
            return $this->refused($notification, $attempts, 'template_off', final: true);
        }

        $outcome = self::sender($notification->channel)->send($notification, $this);

        if ($outcome['sent']) {
            return $this->delivered($notification, $attempts, $outcome['reply']);
        }

        return $this->refused(
            $notification,
            $attempts,
            (string) $outcome['error'],
            final: $outcome['final'],
            reply: $outcome['reply'],
        );
    }

    /**
     * The mobile number an SMS to this account goes to, or null.
     *
     * The account's own number, and for a household's account, which is
     * usually opened without one, the number on the household's file. Read
     * at the moment of sending and never written onto the row (rule 10).
     */
    public function smsNumberFor(User $user): ?string
    {
        return MtnSms::number($this->phoneOf($user));
    }

    /**
     * T-480 — the account's phone as it is kept, read at the moment of
     * sending (SMS now, WhatsApp once connected), or null.
     */
    public function phoneOf(User $user): ?string
    {
        try {
            $phone = $user->phone_encrypted;

            if (blank($phone) && $user->isFamily()) {
                $phone = Beneficiary::query()
                    ->where('user_id', $user->getKey())
                    ->latest('id')
                    ->first()
                    ?->phone_encrypted;
            }
        } catch (Throwable) {
            // A value that no longer decrypts is no number to send to.
            return null;
        }

        return blank($phone) ? null : (string) $phone;
    }

    /**
     * T-481 — the number a message to a family with no active account goes
     * to: the phone on its file, decrypted here, if it is a Syrian mobile.
     */
    public function smsNumberForFile(Beneficiary $file): ?string
    {
        try {
            return MtnSms::number($file->phone_encrypted);
        } catch (Throwable) {
            // A value that no longer decrypts is no number to send to.
            return null;
        }
    }

    /**
     * T-469 — the number a message about a gift card goes to, or null.
     *
     * The card's own message (`gift_card_to_recipient`) goes to the number
     * the giver typed for the recipient, and only while the giver's tick is
     * on the card; any other goes to the giver's own number on the donor
     * record. Both are encrypted where they live and read here at the moment
     * of sending, never written onto the row (rule 10).
     */
    public function smsNumberForGift(Gift $gift, string $templateKey): ?string
    {
        try {
            if ($templateKey === 'gift_card_to_recipient') {
                return $gift->sms_to_recipient ? MtnSms::number($gift->dialNumber()) : null;
            }

            return MtnSms::number($gift->donation?->donor?->phone_encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * T-425 — a refused send counted on the row with the kind of error only,
     * and a time to try again until the policy's tries are spent. `final`
     * spends them at once, for a refusal no retry can change.
     */
    private function refused(AppNotification $notification, int $attempts, string $error, bool $final = false, ?string $reply = null): bool
    {
        $max = (int) Setting::value('notification_retry_max_attempts', config('sanabel.setting_defaults.notification_retry_max_attempts'));
        $backoff = (int) Setting::value('notification_retry_backoff_minutes', config('sanabel.setting_defaults.notification_retry_backoff_minutes'));
        $spent = $final || $attempts >= $max;

        $notification->forceFill([
            'status' => $spent ? 'failed' : 'retrying',
            'attempts' => $attempts,
            'last_error' => substr($error, 0, 120),
            'next_attempt_at' => $spent ? null : now()->addMinutes($backoff * $attempts),
            'sending_until' => null,
            'provider_reply' => $reply,
        ])->save();

        return false;
    }

    private function delivered(AppNotification $notification, int $attempts, ?string $reply = null): bool
    {
        $notification->forceFill([
            'status' => 'sent',
            'sent_at' => now(),
            'attempts' => $attempts,
            'next_attempt_at' => null,
            'sending_until' => null,
            'provider_reply' => $reply,
        ])->save();

        return true;
    }

    public function render(AppNotification $notification): array
    {
        $payload = $notification->payload_json ?? [];
        $replace = [];

        foreach ($payload as $key => $value) {
            $replace[':'.$key] = (string) $value;
        }

        // T-481 — a lapse notice written before the count was carried reads
        // the number the setting holds now rather than a bare «:count».
        if ($notification->template_key === 'sponsorship_lapsed' && ! isset($payload['count'])) {
            $replace[':count'] = (string) Setting::value(
                'sponsorship_lapse_after_unpaid',
                config('sanabel.setting_defaults.sponsorship_lapse_after_unpaid')
            );
        }

        // T-469 — a gift notice written before its link was carried kept the
        // card's token as `ref`, so its link is rebuilt from it; anything else
        // points to the sign-in, where the giver's cards are.
        if (! isset($payload['url']) && $notification->template_key === 'gift_card_ready' && filled($payload['ref'] ?? null)) {
            $payload['url'] = route('gift.card', ['token' => (string) $payload['ref']]);
            $replace[':url'] = $payload['url'];
        }

        $replace += [':url' => route('login')];

        // T-481 — the kind of change in words, not the class and event it was
        // recorded under (`User.updated`). Rows written before are read the same.
        if ($notification->template_key === 'security_alert' && isset($payload['ref'])) {
            $replace[':ref'] = SecurityAlerts::label((string) $payload['ref']);
        }

        // T-484 — a notice written before the clause existed says nothing.
        $replace += [':on_behalf' => ''];

        // T-480 — the text the association set for the template, or the default.
        $template = NotificationTemplate::for((string) $notification->template_key);

        $body = strtr($template?->bodyText() ?? __('notifications.'.$notification->template_key.'.body'), $replace);

        if (str_contains($body, ':giver')) {
            $body = $this->withGiver($body, trim((string) $notification->gift?->giver_name_ar));
        }

        return [
            'subject' => $template?->subjectText() ?? __('notifications.'.$notification->template_key.'.subject'),
            'body' => $body,
            'url' => (string) ($payload['url'] ?? route('login')),
        ];
    }

    /**
     * T-469 — the giver's name as they typed it, read from the gift when the
     * text is made and never kept on the row. Cut, with «…», as far as the
     * text needs to fit one message with its link; a giver who wanted no name
     * typed «فاعل خير» (T-462), and that is what is written.
     */
    private function withGiver(string $body, string $giver): string
    {
        $text = str_replace(':giver', $giver, $body);

        while (MtnSms::tooLong($text) && mb_strlen($giver) > 1) {
            $giver = mb_substr($giver, 0, mb_strlen($giver) - 1);
            $text = str_replace(':giver', rtrim($giver).'…', $body);
        }

        return $text;
    }
}
