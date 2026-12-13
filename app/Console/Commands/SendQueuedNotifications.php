<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * T-34 — in-app and email only. In-app notifications are already readable the
 * moment they are queued; this command sends the email copies.
 *
 * T-425 — it also takes the rows a refused send left `retrying` once their
 * wait is over. One refusal no longer stops the batch: the service records
 * it on the row and the loop moves on.
 */
class SendQueuedNotifications extends Command
{
    protected $signature = 'sanabel:send-notifications {--limit=200}';

    protected $description = 'Send queued email notifications, retry the ones due, and mark in-app ones as delivered';

    public function handle(NotificationService $notifications): int
    {
        $due = AppNotification::query()
            ->where(fn ($q) => $q
                ->where('status', 'queued')
                ->orWhere(fn ($q) => $q->where('status', 'retrying')->where('next_attempt_at', '<=', now())))
            // T-429 — a row another sender holds is left to it.
            ->where(fn ($q) => $q->whereNull('sending_until')->orWhere('sending_until', '<', now()))
            ->with('recipient')
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $failed = 0;

        foreach ($due as $notification) {
            if (! $notifications->deliver($notification)) {
                $failed++;
            }
        }

        $delivered = $due->count() - $failed;

        $this->info("Delivered {$delivered} notification(s), {$failed} refused.");

        return self::SUCCESS;
    }
}
