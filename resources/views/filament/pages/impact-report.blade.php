<x-filament-panels::page>
    {{--
        T-436 — the admin panel has no theme of its own, so Tailwind's print
        variants are not built for it. The print rules are written here.
    --}}
    <style>
        .impact-print-only { display: none; }
        @media print {
            .fi-sidebar, .fi-topbar, .fi-header-actions, .fi-header, .impact-filters { display: none !important; }
            .fi-main, .fi-main-ctn { max-width: none !important; padding: 0 !important; margin: 0 !important; }
            .impact-print-only { display: block; }
            .impact-section { break-inside: avoid; }
        }
    </style>

    @php($report = $this->getReport())
    @php($min = $this->minCell())
    @php($names = $this->filterNames())

    <div class="impact-filters">
        {{ $this->form }}
    </div>

    @if ($report === null)
        <p class="text-sm" style="color: rgb(var(--danger-600));">{{ __('sanabel.impact.invalid_period') }}</p>
    @else
        <div class="impact-print-only">
            <h1 class="text-xl font-bold">
                {{ \App\Models\Setting::value('association_legal_name', config('sanabel.setting_defaults.association_legal_name')) }}
            </h1>
            <h2 class="text-lg font-bold">{{ __('sanabel.impact.title') }}</h2>
            <p class="text-sm">
                {{ __('sanabel.impact.print_header.period', ['from' => $this->period()[0]->toDateString(), 'to' => $this->period()[1]->toDateString()]) }}
            </p>
            @foreach ($names as $key => $name)
                <p class="text-sm">
                    {{ __('sanabel.impact.print_header.filter', ['label' => __('sanabel.impact.'.$key), 'value' => $name]) }}
                </p>
            @endforeach
            <p class="text-sm">{{ __('sanabel.impact.print_header.printed_at', ['date' => now()->toDateString()]) }}</p>
        </div>

        {{-- T-475 — a figure the front page's strip also shows is printed
             under the strip's own words (ImpactReport::SHARED). --}}
        @php($sections = [
            'reach' => ['families_helped' => false],
            'disbursed' => [
                'support_amount' => true,
                'distributions_families' => false, 'distributions_amount' => true,
                'referrals_families' => false, 'referrals_used' => false,
            ],
            'campaigns' => ['campaigns_completed' => false],
            'collected' => ['collected' => true, 'donations' => false],
        ])

        @foreach ($sections as $section => $keys)
            <x-filament::section :heading="__('sanabel.impact.sections.'.$section)" class="impact-section">
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($keys as $key => $isMoney)
                        @php($cell = $report[$key])
                        <div class="rounded-xl border p-3" style="border-color: rgb(var(--gray-200));" data-cell="{{ $key }}">
                            <dt class="text-xs" style="color: rgb(var(--gray-500));">
                                {{ isset(\App\Filament\Pages\ImpactReport::SHARED[$key]) ? __('sanabel.public.stat_'.\App\Filament\Pages\ImpactReport::SHARED[$key]) : __('sanabel.impact.keys.'.$key) }}
                            </dt>
                            <dd class="mt-1 text-xl font-bold tabular-nums">
                                @if ($cell['state'] === 'shown')
                                    {{ number_format($cell['value']) }}
                                    @if ($isMoney)
                                        <span class="text-xs font-normal" style="color: rgb(var(--gray-500));">{{ \App\Services\Money::short() }}</span>
                                    @endif
                                @elseif ($cell['state'] === 'suppressed')
                                    <span class="text-base">
                                        {{ $isMoney ? __('sanabel.impact.suppressed_amount', ['n' => $min]) : __('sanabel.impact.suppressed', ['n' => $min]) }}
                                    </span>
                                @else
                                    <span class="text-sm font-normal" style="color: rgb(var(--gray-500));">{{ __('sanabel.impact.not_applicable') }}</span>
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </x-filament::section>
        @endforeach

        <p class="text-xs" style="color: rgb(var(--gray-500));">{{ __('sanabel.impact.note', ['n' => $min]) }}</p>
        <p class="text-xs" style="color: rgb(var(--gray-500));">{{ __('sanabel.impact.funding_note') }}</p>
    @endif
</x-filament-panels::page>
