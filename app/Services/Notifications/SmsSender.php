<?php

namespace App\Services\Notifications;

use App\Models\AppNotification;
use App\Services\MtnSms;
use App\Services\NotificationService;
use Throwable;

/**
 * T-438 — one SMS row, through MTN's gateway; MTN is the only SMS gateway
 * (15 December: «نعتمد MTN فقط»).
 *
 * A channel switched off since the row was queued, a recipient who no
 * longer has a Syrian mobile, and a text over the gateway's limit are
 * refused for good: trying again changes none of them, and none of them
 * makes a request. Any other refusal is the gateway's or the network's,
 * and takes the same retry policy as a refused mail.
 */
final class SmsSender implements ChannelSender
{
    public function ready(): bool
    {
        return MtnSms::enabled();
    }

    public function send(AppNotification $notification, NotificationService $service): array
    {
        if (! MtnSms::enabled()) {
            return ['sent' => false, 'error' => 'sms_off', 'final' => true, 'reply' => null];
        }

        $number = match (true) {
            $notification->recipient !== null => $service->smsNumberFor($notification->recipient),
            $notification->gift !== null => $service->smsNumberForGift($notification->gift, $notification->template_key),
            // T-481 — a family with no active account, on its file's phone.
            $notification->beneficiary !== null => $service->smsNumberForFile($notification->beneficiary),
            default => null,
        };

        if ($number === null) {
            return ['sent' => false, 'error' => 'no_phone', 'final' => true, 'reply' => null];
        }

        try {
            $text = $service->render($notification)['body'];
        } catch (Throwable $e) {
            return ['sent' => false, 'error' => class_basename($e), 'final' => false, 'reply' => null];
        }

        $result = app(MtnSms::class)->send($number, $text);
        $reply = $result['reply'] === '' ? null : mb_substr($result['reply'], 0, MtnSms::STORED_REPLY);

        return [
            'sent' => $result['sent'],
            'error' => $result['sent'] ? null : (string) $result['error'],
            'final' => in_array($result['error'], ['too_long', 'bad_number', 'not_configured'], true),
            'reply' => $reply,
        ];
    }
}
