<?php

namespace App\Livewire;

use App\Models\AppNotification;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * T-446 — «الإشعارات» for a donor and for a household on the public site: the
 * same in-app notices the bell shows staff, for the account signed in and for
 * nobody else, twenty to a page. Opening one marks it read.
 *
 * Each notice is its template rendered with the payload the service kept, and
 * that payload holds only the keys the service allows (rule 10): a reference,
 * a file number, a period — never a name, a number or a wallet.
 */
class PortalNotifications extends Component
{
    use WithPagination;

    public const PER_PAGE = 20;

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

        $page = AppNotification::query()
            ->inboxOf($user)
            ->latest('id')
            ->paginate(self::PER_PAGE);

        return view('livewire.portal-notifications', [
            'page' => $page,
            'items' => $page->getCollection()->map(fn (AppNotification $n) => ['row' => $n] + $notifications->render($n)),
            'unread' => AppNotification::unreadCountFor($user),
            'home' => $user->isFamily() ? route('family.portal') : route('donor.portal'),
        ])->layout('layouts.app');
    }
}
