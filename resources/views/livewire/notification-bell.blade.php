{{--
    T-446 — the bell: the signed-in account's own in-app notices, the latest
    twenty, and the count of those not yet read. A notice is opened by
    clicking it, which marks it read.
--}}
<div>
    <x-filament::dropdown placement="bottom-end" width="md" max-height="28rem">
        <x-slot name="trigger">
            <x-filament::icon-button
                icon="heroicon-o-bell"
                color="gray"
                size="lg"
                :label="__('sanabel.inbox.bell')"
                :badge="$unread ?: null"
                badge-color="danger"
                data-testid="inbox-bell"
            />
        </x-slot>

        <div class="flex items-center justify-between gap-2 px-4 py-2">
            <span class="text-sm font-semibold text-gray-950 dark:text-white">
                {{ __('sanabel.inbox.title') }}
                @if ($unread)
                    <span class="text-xs font-normal text-gray-500 dark:text-gray-400">— {{ __('sanabel.inbox.unread_count', ['count' => $unread]) }}</span>
                @endif
            </span>

            @if ($unread)
                <x-filament::link tag="button" size="sm" wire:click="markAllRead">
                    {{ __('sanabel.inbox.mark_all_read') }}
                </x-filament::link>
            @endif
        </div>

        <x-filament::dropdown.list>
            @forelse ($items as $item)
                <button type="button"
                        wire:click="open({{ $item['row']->id }})"
                        wire:key="inbox-{{ $item['row']->id }}"
                        @class([
                            'block w-full rounded-lg px-3 py-2 text-start text-sm transition hover:bg-gray-50 dark:hover:bg-white/5',
                            'bg-gray-50 dark:bg-white/5' => $item['row']->read_at === null,
                        ])>
                    <span class="flex items-center justify-between gap-2">
                        <span @class(['flex items-center gap-2 text-gray-950 dark:text-white', 'font-semibold' => $item['row']->read_at === null])>
                            @if ($item['row']->read_at === null)
                                <span class="h-1.5 w-1.5 shrink-0 rounded-full bg-primary-600" aria-hidden="true"></span>
                            @endif
                            {{ $item['subject'] }}
                        </span>
                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $item['row']->created_at?->diffForHumans() }}</span>
                    </span>
                    <span class="mt-1 block text-gray-600 dark:text-gray-300">{{ $item['body'] }}</span>
                    @if ($item['row']->read_at === null)
                        <span class="sr-only">{{ __('sanabel.inbox.unread') }}</span>
                    @endif
                </button>
            @empty
                <p class="px-3 py-4 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('sanabel.inbox.empty') }}</p>
            @endforelse
        </x-filament::dropdown.list>

        <div class="border-t border-gray-100 px-4 py-2 text-center dark:border-white/10">
            <x-filament::link :href="$allUrl" size="sm">
                {{ __('sanabel.inbox.show_all') }}
            </x-filament::link>
        </div>
    </x-filament::dropdown>
</div>
