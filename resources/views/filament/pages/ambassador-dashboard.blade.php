<x-filament-panels::page>
    {{ $this->form }}

    @php($cards = $this->getCards())

    <div class="grid gap-4 md:grid-cols-2">
        @foreach ($cards as $key => $card)
            <x-filament::section>
                <x-slot name="heading">{{ __('sanabel.ambassador_kpis.cards.'.$key) }}</x-slot>

                <dl class="grid grid-cols-2 gap-2 text-sm">
                    @foreach ($card['values'] as $name => $value)
                        <dt class="text-gray-500 dark:text-gray-400">{{ $this->label($name) }}</dt>
                        <dd class="font-medium tabular-nums">
                            @if (is_array($value))
                                {{ array_is_list($value)
                                    ? (implode('، ', $value) ?: '—')
                                    : (collect($value)->map(fn ($v, $k) => $this->label((string) $k).': '.$v)->join('، ') ?: '—') }}
                            @elseif ($value === null)
                                {{ __('sanabel.ambassador_kpis.unavailable') }}
                            @else
                                {{ is_numeric($value) ? number_format((float) $value, is_float($value) ? 1 : 0) : $value }}
                            @endif
                        </dd>
                    @endforeach
                </dl>

                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ $card['definition'] }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('sanabel.ambassador_kpis.period') }}: <span dir="ltr">{{ $card['period'] }}</span> ·
                    {{ __('sanabel.ambassador_kpis.updated') }}: <span dir="ltr">{{ $card['updated_at'] }}</span>
                </p>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
