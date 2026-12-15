<?php

namespace App\Services\Notifications;

use App\Models\AppNotification;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class EmailSender implements ChannelSender
{
    public function ready(): bool
    {
        return true;
    }

    public function send(AppNotification $notification, NotificationService $service): array
    {
        /*
         | T-446 — a mail with nowhere to go used to be marked `sent`: the
         | screen of failed sends never showed it, and nobody knew the
         | recipient had not been told. It is refused for good instead, as
         | an SMS to an account with no mobile is; trying again changes
         | nothing until the account has an address.
         */
        if (blank($notification->recipient?->email)) {
            return ['sent' => false, 'error' => 'no_address', 'final' => true, 'reply' => null];
        }

        try {
            $rendered = $service->render($notification);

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
        } catch (Throwable $e) {
            return ['sent' => false, 'error' => class_basename($e), 'final' => false, 'reply' => null];
        }

        return ['sent' => true, 'error' => null, 'final' => false, 'reply' => null];
    }
}
