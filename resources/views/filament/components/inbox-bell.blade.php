{{-- T-446 — the signed-in account's own notices; see App\Livewire\NotificationBell. --}}
@auth
    @livewire(\App\Livewire\NotificationBell::class)
@endauth
