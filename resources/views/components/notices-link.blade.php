{{--
    T-446 — the door from the account's own page to its notices. On a phone
    the bottom bar's account tab leads to that page and carries the unread
    dot; this is where the dot sends the reader on to.
--}}
@php($unreadNotices = \App\Models\AppNotification::unreadCountFor(auth()->user()))
<a href="{{ route('portal.notifications') }}" class="btn-secondary no-underline" data-testid="notices-link">
    {{ __('sanabel.inbox.title') }}
    @if ($unreadNotices)
        <span class="badge bg-red-600 text-white">{{ $unreadNotices }}</span>
    @endif
</a>
