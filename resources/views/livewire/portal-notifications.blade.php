<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl">{{ __('sanabel.inbox.title') }}</h1>
            @if ($unread)
                <p class="mt-1 text-sm" style="color: var(--text-muted);">
                    {{ __('sanabel.inbox.unread_count', ['count' => $unread]) }}
                </p>
            @endif
        </div>

        <div class="flex flex-wrap gap-3">
            @if ($unread)
                <button type="button" wire:click="markAllRead" class="btn-secondary">
                    {{ __('sanabel.inbox.mark_all_read') }}
                </button>
            @endif
            <a href="{{ $home }}" class="btn-secondary no-underline">{{ __('sanabel.public.account_home') }}</a>
        </div>
    </div>

    @if ($items->isEmpty())
        <x-empty-state :title="__('sanabel.inbox.empty')" :body="__('sanabel.inbox.empty_help')" />
    @else
        <ul class="space-y-3">
            @foreach ($items as $item)
                <li wire:key="notice-{{ $item['row']->id }}">
                    <button type="button"
                            wire:click="open({{ $item['row']->id }})"
                            class="card block w-full text-start"
                            @if ($item['row']->read_at === null) style="border-color: var(--accent);" @endif
                            data-testid="notice">
                        <span class="flex items-start justify-between gap-3">
                            <span class="flex items-center gap-2 font-semibold">
                                @if ($item['row']->read_at === null)
                                    <span class="h-2 w-2 shrink-0 rounded-full" style="background-color: var(--accent);" aria-hidden="true"></span>
                                    <span class="sr-only">{{ __('sanabel.inbox.unread') }}</span>
                                @endif
                                {{ $item['subject'] }}
                            </span>
                            <span class="shrink-0 text-xs" style="color: var(--text-muted);">{{ $item['row']->created_at?->diffForHumans() }}</span>
                        </span>
                        <span class="mt-2 block text-sm" style="color: var(--text-muted);">{{ $item['body'] }}</span>
                    </button>
                    {{-- T-469 — a notice that carries a link, a gift card's, opens it. --}}
                    @if (filled($item['row']->payload_json['url'] ?? null))
                        <a href="{{ $item['row']->payload_json['url'] }}" class="mt-2 block text-sm" data-testid="notice-link">
                            {{ __('sanabel.inbox.open_link') }}
                        </a>
                    @endif
                </li>
            @endforeach
        </ul>

        <div>{{ $page->links() }}</div>
    @endif
</div>
