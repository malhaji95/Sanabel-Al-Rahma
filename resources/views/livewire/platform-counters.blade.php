{{--
    T-183 — the figures, asked again every few seconds while they are on the
    screen. `.visible` stops the polling the moment the strip scrolls away,
    so a page left open overnight does not keep asking.

    A single root element: a Livewire component whose root is an `@if` is
    never attached, and the strip would freeze on its first answer.
--}}
<div wire:poll.visible.15s>
    @if ($figures->isNotEmpty())
        {{-- T-441 — two to a row at every width, as their mockup draws it;
             the last row carries no rule under it, and the second of each
             pair a rule on the side it shares with the first. --}}
        @php($lastRowFrom = $figures->count() - ($figures->count() % 2 ?: 2))
        <section class="card mt-6 !p-0" aria-label="{{ __('sanabel.public.stats') }}" aria-live="polite">
            <div class="grid grid-cols-2">
                @foreach ($figures as [$key, $value, $label, $icon, $colour, $isMoney])
                    <div @class([
                            'p-4 text-center',
                            'border-b' => $loop->index < $lastRowFrom,
                            'border-s' => $loop->index % 2 === 1,
                         ])
                         style="border-color: var(--border);"
                         data-figure="{{ $key }}">
                        <x-brand.icon :name="$icon" class="mx-auto mb-1.5 h-6 w-6" style="color: {{ $colour }};" />
                        <p class="tabular text-2xl font-bold" style="color: {{ $colour }};">
                            {{ number_format($value) }}
                            @if ($isMoney)
                                <span class="text-xs font-normal" style="color: var(--text-muted);">{{ \App\Services\Money::label() }}</span>
                            @endif
                        </p>
                        <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ $label }}</p>
                    </div>
                @endforeach
            </div>
        </section>

        @if ($disbursedNote)
            <p class="mt-3 text-xs leading-relaxed" style="color: var(--text-muted);">
                {{ __('sanabel.public.disbursed_note') }}
            </p>
        @endif
    @endif
</div>
