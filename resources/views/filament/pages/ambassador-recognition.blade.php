<x-filament-panels::page>
    <div class="flex items-center gap-3">
        <label for="recognition-year" class="text-sm">{{ __('sanabel.ambassador_year.year') }}</label>
        <select id="recognition-year" wire:model.live="year" class="rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
            @foreach ($this->years() as $y)
                <option value="{{ $y }}">{{ $y }}</option>
            @endforeach
        </select>
        <span class="text-sm text-gray-500 dark:text-gray-400">
            {{ $this->isClosed() ? __('sanabel.ambassador_year.is_closed') : __('sanabel.ambassador_year.is_open', ['date' => \App\Services\AmbassadorYear::closableFrom($year)->toDateString()]) }}
        </span>
    </div>

    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('sanabel.ambassador_year.formula') }}</p>

    @php($rows = $this->getRows())

    @if ($rows->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('sanabel.ambassador_year.none') }}</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-start text-xs text-gray-500 dark:text-gray-400">
                        @foreach (['rank', 'ambassador', 'index', 'financial', 'new', 'months', 'returning', 'unique', 'awards', 'consent'] as $col)
                            <th class="px-2 py-2 text-start font-medium">{{ __('sanabel.ambassador_year.columns.'.$col) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="border-t border-gray-200 dark:border-gray-700">
                            <td class="px-2 py-2 tabular-nums">{{ $row['rank'] }}</td>
                            <td class="px-2 py-2"><span dir="ltr">{{ $row['code'] }}</span>@if ($row['name']) · {{ $row['name'] }}@endif</td>
                            <td class="px-2 py-2 tabular-nums">{{ number_format($row['index_score'] / 100, 2) }}</td>
                            <td class="px-2 py-2 tabular-nums">{{ number_format($row['financial_points']) }}</td>
                            <td class="px-2 py-2 tabular-nums">{{ $row['new_count'] }}</td>
                            <td class="px-2 py-2 tabular-nums">{{ $row['qualifying_months'] }}</td>
                            <td class="px-2 py-2 tabular-nums">{{ $row['returning_count'] }}</td>
                            <td class="px-2 py-2 tabular-nums">{{ $row['unique_qualified'] }}</td>
                            <td class="px-2 py-2">{{ collect($row['awards'])->map(fn ($a) => __('sanabel.ambassador_year.awards.'.$a))->join('، ') ?: '—' }}</td>
                            <td class="px-2 py-2">{{ $row['consent'] ? __('sanabel.ambassador_year.consent_yes') : __('sanabel.ambassador_year.consent_no') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
