<?php

namespace App\Livewire;

use App\Filament\Pages\Inbox;
use App\Models\AppNotification;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * T-446 — «Notifications (in-app + email)», docs/01-scope.md. The in-app rows
 * were written and never shown: nothing listed them to the account they were
 * written to, and nothing marked one read.
 *
 * The bell in every panel's top bar: the count of the signed-in account's
 * unread notices, and the latest twenty, each rendered from its template the
 * same way the mail is. Opening one marks it read. The rest are on the inbox
 * page, a page at a time.
 */
class NotificationBell extends Component
{
    public const LATEST = 20;

    public function open(int $id): void
    {
        $notification = AppNotification::query()->inboxOf(auth()->user())->findOrFail($id);

        Gate::authorize('open', $notification);

        $notification->markRead();
    }

    public function markAllRead(): void
    {
        AppNotification::markAllReadFor(auth()->user());
    }

    public function render(NotificationService $notifications)
    {
        $user = auth()->user();

        $items = AppNotification::query()
            ->inboxOf($user)
            ->latest('id')
            ->limit(self::LATEST)
            ->get()
            ->map(fn (AppNotification $n) => ['row' => $n] + $notifications->render($n));

        return view('livewire.notification-bell', [
            'items' => $items,
            'unread' => AppNotification::unreadCountFor($user),
            'allUrl' => Inbox::getUrl(),
        ]);
    }
}
