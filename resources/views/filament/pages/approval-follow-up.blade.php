<x-filament-panels::page>
    {{--
        T-125 — the two queues, by whoever is holding them and by how long.
        T-470 — both tables age a file from the moment it entered its present
        status, and the delegate's table breaks each account down by the four
        statuses it counts; every number opens the files it counts.
    --}}
    @php($tables = [
        [
            'heading' => __('sanabel.follow_up.awaiting_delegate'),
            'who' => __('sanabel.follow_up.opened_by'),
            'since' => __('sanabel.follow_up.since_status'),
            'rows' => $this->awaitingDelegate(),
            'statuses' => \App\Services\CaseService::AWAITING_FIELD,
        ],
        [
            'heading' => __('sanabel.follow_up.awaiting_supervisor'),
            'who' => __('sanabel.follow_up.area'),
            'since' => __('sanabel.follow_up.since_status'),
            'rows' => $this->awaitingSupervisor(),
            'statuses' => [],
        ],
    ])

    @foreach ($tables as $table)
        <x-filament::section :heading="$table['heading']" :description="$table['since']">
            @if (empty($table['rows']))
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('sanabel.follow_up.nothing_waiting') }}
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-xs text-gray-500 dark:text-gray-400">
                                <th class="p-2 text-start">{{ $table['who'] }}</th>
                                @foreach ($table['statuses'] as $status)
                                    <th class="p-2 text-start">{{ __('sanabel.status.'.$status) }}</th>
                                @endforeach
                                <th class="p-2 text-start">{{ __('sanabel.follow_up.total') }}</th>
                                {{-- T-316 — the heading says the hour the
                                     association set, not the hour we once
                                     wrote into it. --}}
                                <th class="p-2 text-start">{{ __('sanabel.follow_up.late', ['hours' => $this::lateHours()]) }}</th>
                                <th class="p-2 text-start">{{ __('sanabel.follow_up.very_late', ['hours' => $this::veryLateHours()]) }}</th>
                                <th class="p-2 text-start">{{ __('sanabel.follow_up.oldest') }}</th>
                                <th class="p-2 text-start"></th>
                            </tr>
                        </thead>

                        <tbody>
                            @foreach ($table['rows'] as $row)
                                <tr class="border-t border-gray-200 dark:border-gray-700">
                                    <td class="p-2">
                                        <span class="font-medium">{{ $row['label'] }}</span>

                                        @if ($row['people'])
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">
                                                {{ $row['people'] }}
                                            </span>
                                        @endif
                                    </td>

                                    {{-- T-470 — each status of the account, its count
                                         opening its files, its late ones under it. --}}
                                    @foreach ($row['statuses'] as $cell)
                                        <td class="p-2 tabular-nums">
                                            @if ($cell['total'])
                                                <a href="{{ $cell['url'] }}" class="font-medium text-primary-600 dark:text-primary-400">
                                                    {{ $cell['total'] }}
                                                </a>

                                                @if ($cell['late'] || $cell['very_late'])
                                                    <span class="block text-xs font-semibold">
                                                        @if ($cell['late'])
                                                            <a href="{{ $cell['late_url'] }}" class="block text-warning-600 dark:text-warning-400">
                                                                {{ __('sanabel.follow_up.late_count', ['count' => $cell['late']]) }}
                                                            </a>
                                                        @endif
                                                        @if ($cell['very_late'])
                                                            <a href="{{ $cell['very_late_url'] }}" class="block text-danger-600 dark:text-danger-400">
                                                                {{ __('sanabel.follow_up.very_late_count', ['count' => $cell['very_late']]) }}
                                                            </a>
                                                        @endif
                                                    </span>
                                                @endif

                                                <span class="block text-xs text-gray-500 dark:text-gray-400">
                                                    {{ __('sanabel.follow_up.oldest_in_status', ['count' => $cell['oldest_hours']]) }}
                                                </span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    @endforeach

                                    <td class="p-2 tabular-nums">
                                        <a href="{{ $row['url'] }}" class="font-medium text-primary-600 dark:text-primary-400">
                                            {{ $row['total'] }}
                                        </a>
                                    </td>

                                    <td class="p-2 tabular-nums">
                                        @if ($row['late'])
                                            <a href="{{ $row['late_url'] }}" class="font-semibold text-warning-600 dark:text-warning-400">
                                                {{ $row['late'] }}
                                            </a>
                                        @else
                                            —
                                        @endif
                                    </td>

                                    <td class="p-2 tabular-nums">
                                        @if ($row['very_late'])
                                            <a href="{{ $row['very_late_url'] }}" class="font-semibold text-danger-600 dark:text-danger-400">
                                                {{ $row['very_late'] }}
                                            </a>
                                        @else
                                            —
                                        @endif
                                    </td>

                                    <td class="p-2 tabular-nums">
                                        {{ __('sanabel.follow_up.hours', ['count' => $row['oldest_hours']]) }}
                                    </td>

                                    <td class="p-2">
                                        <a href="{{ $row['url'] }}" class="text-primary-600 dark:text-primary-400">
                                            {{ __('sanabel.follow_up.open_list') }}
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
