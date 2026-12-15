<?php

namespace App\Services\Notifications;

use App\Models\AppNotification;
use App\Services\NotificationService;

/** T-480 — the row is the in-app notice: it is in the reader's inbox already. */
final class InAppSender implements ChannelSender
{
    public function ready(): bool
    {
        return true;
    }

    public function send(AppNotification $notification, NotificationService $service): array
    {
        return ['sent' => true, 'error' => null, 'final' => false, 'reply' => null];
    }
}
