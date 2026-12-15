<?php

namespace App\Services\Notifications;

use App\Models\AppNotification;
use App\Services\NotificationService;

/**
 * T-480 — one channel a notification row goes out on.
 *
 * Four of them (in-app, email, SMS, WhatsApp), so the contract earns its
 * place by the three-cases rule. Connecting a channel later — WhatsApp
 * Business API — is one class behind this and its config.
 *
 * A sender never throws and never logs: it says what happened, with the
 * kind of error only (rule 10), and NotificationService writes it on the row
 * and applies the retry policy.
 */
interface ChannelSender
{
    /** Whether this server can send on the channel; while it cannot, no row is written for it. */
    public function ready(): bool;

    /**
     * `final` is a refusal no retry can change. `reply` is the start of the
     * provider's answer, made safe to keep.
     *
     * @return array{sent: bool, error: ?string, final: bool, reply: ?string}
     */
    public function send(AppNotification $notification, NotificationService $service): array;
}
