{{--
    T-494 — «والإنجازات وقياس الأثر … بالربط مع المنظومة نفسها». Four totals
    read from the system, and no name behind any of them.
--}}
<section id="impact" class="mt-10 scroll-mt-24" data-testid="volunteer-impact">
    <h2 class="text-xl">{{ __('sanabel.volunteer_path.impact_title') }}</h2>
    <p class="mt-1 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer_path.impact_lead') }}</p>

    <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
        @foreach ($path['impact'] as $key => $value)
            <div class="card text-center" data-testid="volunteer-impact-{{ $key }}">
                <p class="tabular text-2xl font-bold" style="color: var(--accent);">
                    {{ is_float($value) ? rtrim(rtrim(number_format($value, 1), '0'), '.') : number_format($value) }}
                </p>
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.volunteer_path.impact.'.$key) }}</p>
            </div>
        @endforeach
    </div>
</section>
