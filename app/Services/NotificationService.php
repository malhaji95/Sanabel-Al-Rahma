<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Beneficiary;
use App\Models\Gift;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * In-app and email (docs/07-decisions.md), and since T-438 SMS for the
 * notices the settings list. Payloads carry a file number, a reference and a
 * link — never a name, ID, phone or wallet (rule 10). An SMS row holds no
 * number either: it is looked up from the recipient when the row is sent.
 */
class NotificationService
{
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

        $safe = array_intersect_key($payload, array_flip(self::SAFE_KEYS));

        /*
         | T-438 — a notice the settings list for SMS also goes by SMS, to a
         | recipient with a Syrian mobile number, while the channel is on.
         | The list decides, whatever channels the caller named.
         */
        if ($recipientId && ! in_array('sms', $channels, true) && MtnSms::wants($templateKey)) {
            $recipient = User::query()->find($recipientId);

            if ($recipient && $this->smsNumberFor($recipient) !== null) {
                $channels[] = 'sms';
            }
        }

        foreach ($channels as $channel) {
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

        $notification = AppNotification::query()->with(['recipient', 'gift'])->findOrFail($notification->getKey());
        $attempts = $notification->attempts;

        if ($notification->channel === 'sms') {
            return $this->deliverSms($notification, $attempts);
        }

        /*
         | T-446 — a mail with nowhere to go used to be marked `sent`: the
         | screen of failed sends never showed it, and nobody knew the
         | recipient had not been told. It is refused for good instead, as
         | an SMS to an account with no mobile is; trying again changes
         | nothing until the account has an address.
         */
        if ($notification->channel === 'email' && blank($notification->recipient?->email)) {
            return $this->refused($notification, $attempts, 'no_address', final: true);
        }

        try {
            $rendered = $this->render($notification);

            if ($notification->channel === 'email') {
                // The body carries a file number and a link — never personal data.
                // T-469 — a body that already holds its link is not given it twice.
                Mail::raw(
                    str_contains($rendered['body'], $rendered['url'])
                        ? $rendered['body']
                        : $rendered['body']."\n\n".$rendered['url'],
                    fn ($message) => $message
                        ->to($notification->recipient->email)
                        ->subject($rendered['subject'])
                );
            }
        } catch (Throwable $e) {
            return $this->refused($notification, $attempts, class_basename($e));
        }

        return $this->delivered($notification, $attempts);
    }

    /**
     * T-438 — one SMS row, through MTN's gateway.
     *
     * A channel switched off since the row was queued, a recipient who no
     * longer has a Syrian mobile, and a text over the gateway's limit are
     * refused for good: trying again changes none of them, and none of them
     * makes a request. Any other refusal is the gateway's or the network's,
     * and takes the same retry policy as a refused mail.
     */
    private function deliverSms(AppNotification $notification, int $attempts): bool
    {
        if (! MtnSms::enabled()) {
            return $this->refused($notification, $attempts, 'sms_off', final: true);
        }

        $number = match (true) {
            $notification->recipient !== null => $this->smsNumberFor($notification->recipient),
            $notification->gift !== null => $this->smsNumberForGift($notification->gift, $notification->template_key),
            default => null,
        };

        if ($number === null) {
            return $this->refused($notification, $attempts, 'no_phone', final: true);
        }

        try {
            $text = $this->render($notification)['body'];
        } catch (Throwable $e) {
            return $this->refused($notification, $attempts, class_basename($e));
        }

        $result = app(MtnSms::class)->send($number, $text);
        $reply = $result['reply'] === '' ? null : mb_substr($result['reply'], 0, MtnSms::STORED_REPLY);

        if ($result['sent']) {
            return $this->delivered($notification, $attempts, $reply);
        }

        return $this->refused(
            $notification,
            $attempts,
            (string) $result['error'],
            final: in_array($result['error'], ['too_long', 'bad_number', 'not_configured'], true),
            reply: $reply,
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

        return MtnSms::number($phone);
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

        // T-469 — a gift notice written before its link was carried kept the
        // card's token as `ref`, so its link is rebuilt from it; anything else
        // points to the sign-in, where the giver's cards are.
        if (! isset($payload['url']) && $notification->template_key === 'gift_card_ready' && filled($payload['ref'] ?? null)) {
            $payload['url'] = route('gift.card', ['token' => (string) $payload['ref']]);
            $replace[':url'] = $payload['url'];
        }

        $replace += [':url' => route('login')];

        $body = strtr(__('notifications.'.$notification->template_key.'.body'), $replace);

        if (str_contains($body, ':giver')) {
            $body = $this->withGiver($body, trim((string) $notification->gift?->giver_name_ar));
        }

        return [
            'subject' => __('notifications.'.$notification->template_key.'.subject'),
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
