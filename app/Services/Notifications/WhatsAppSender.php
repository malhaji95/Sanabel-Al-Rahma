<?php

namespace App\Services\Notifications;

use App\Models\AppNotification;
use App\Services\NotificationService;

/**
 * T-480 — «التأكد من الجاهزية البرمجية لربط WhatsApp Business API
 * مستقبلاً», 15 December.
 *
 * Not connected to any provider. The channel exists in the templates and on
 * their screen, and until send() is written and `services.whatsapp` is set it
 * is shown «غير مربوط بعد»: `ready()` is false, so NotificationService
 * writes no row for it and nothing is sent.
 *
 * Connecting it is this class and its config: `send()` makes the one request
 * the provider takes and returns what happened in the same shape as
 * SmsSender, never throwing and never logging the number (rule 10);
 * IMPLEMENTED turns true; and the account's values are set. The number is read at the moment of
 * sending with NotificationService::phoneOf, as an SMS's is.
 */
final class WhatsAppSender implements ChannelSender
{
    /**
     * Whether send() talks to a provider. Until it does, setting the account's
     * values on the server must not start writing rows that can only fail:
     * connecting the channel is writing send() and turning this to true.
     */
    public const IMPLEMENTED = false;

    public static function configured(): bool
    {
        return filled(config('services.whatsapp.token')) && filled(config('services.whatsapp.phone_number_id'));
    }

    /** Implemented and configured: the one test of whether anything is written for WhatsApp. */
    public static function connected(): bool
    {
        return self::IMPLEMENTED && self::configured();
    }

    public function ready(): bool
    {
        return self::connected();
    }

    public function send(AppNotification $notification, NotificationService $service): array
    {
        // No provider is connected yet: refused for good, and no request made.
        return ['sent' => false, 'error' => 'not_configured', 'final' => true, 'reply' => null];
    }
}
