<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * In-app and email only (docs/07-decisions.md). Payloads carry a file number,
 * a reference and a link — never a name, ID, phone or wallet (rule 10).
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
    ];

    public function send(?int $recipientId, string $templateKey, array $payload = [], array $channels = ['in_app', 'email']): void
    {
        if (! $recipientId) {
            return;
        }

        $safe = array_intersect_key($payload, array_flip(self::SAFE_KEYS));

        foreach ($channels as $channel) {
            AppNotification::create([
                'channel' => $channel,
                'recipient_id' => $recipientId,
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

        $notification = AppNotification::query()->with('recipient')->findOrFail($notification->getKey());
        $attempts = $notification->attempts;

        try {
            $rendered = $this->render($notification);

            if ($notification->channel === 'email' && $notification->recipient?->email) {
                // The body carries a file number and a link — never personal data.
                Mail::raw(
                    $rendered['body']."\n\n".$rendered['url'],
                    fn ($message) => $message
                        ->to($notification->recipient->email)
                        ->subject($rendered['subject'])
                );
            }
        } catch (Throwable $e) {
            $max = (int) Setting::value('notification_retry_max_attempts', config('sanabel.setting_defaults.notification_retry_max_attempts'));
            $backoff = (int) Setting::value('notification_retry_backoff_minutes', config('sanabel.setting_defaults.notification_retry_backoff_minutes'));
            $spent = $attempts >= $max;

            $notification->forceFill([
                'status' => $spent ? 'failed' : 'retrying',
                'attempts' => $attempts,
                'last_error' => substr(class_basename($e), 0, 120),
                'next_attempt_at' => $spent ? null : now()->addMinutes($backoff * $attempts),
                'sending_until' => null,
            ])->save();

            return false;
        }

        $notification->forceFill([
            'status' => 'sent',
            'sent_at' => now(),
            'attempts' => $attempts,
            'next_attempt_at' => null,
            'sending_until' => null,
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

        return [
            'subject' => __('notifications.'.$notification->template_key.'.subject'),
            'body' => strtr(__('notifications.'.$notification->template_key.'.body'), $replace),
            'url' => route('login'),
        ];
    }
}
