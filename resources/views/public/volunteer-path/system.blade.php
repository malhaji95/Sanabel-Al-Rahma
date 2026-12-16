{{--
    T-494 — the volunteer path's page, from the system itself (16 December):
    «شاملة للتسجيل والفرص التطوعية والحملات والمبادرات المتاحة للتبرع، ودعم
    المسار بشكل عام». Under the association's own words and banner, which
    stay theirs to edit.

    «قيد التجهيز» still works as T-478 built it: the notice is shown above and
    every action button goes — registering, applying, supporting. What is
    read (the opportunities, the campaigns' cards) stays.

    Public fields only: an opportunity is a public place, a locality and a
    time; never a volunteer's name, never a family's address (ت19).
--}}
@php($actions = ! $page->is_preparing)

{{-- (1) Registration, while the door is open. --}}
<section id="register" class="card mt-6 scroll-mt-24" data-testid="volunteer-register">
    <h2 class="text-xl">{{ __('sanabel.volunteer_path.register_title') }}</h2>

    @if ($path['registrationOpen'] && $actions)
        <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">
            {{ __('sanabel.volunteer_path.register_open') }}
        </p>
        <a href="{{ route('volunteer.join') }}" class="btn-primary mt-4 inline-flex no-underline" data-testid="volunteer-register-button">
            {{ __('sanabel.volunteer_path.register') }}
        </a>
    @else
        <p class="mt-3 flex flex-wrap items-center gap-2 text-sm" role="status" data-testid="volunteer-register-closed">
            <span class="badge bg-gold-100 text-gold-800 dark:bg-gold-900/50 dark:text-gold-100">
                {{ __('sanabel.volunteer_path.register_closed') }}
            </span>
            <span style="color: var(--text-muted);">{{ __('sanabel.volunteer_path.register_closed_help') }}</span>
        </p>
    @endif
</section>

{{-- (2) The published opportunities yet to start, while the door is open. --}}
<section id="opportunities" class="mt-10 scroll-mt-24" data-testid="volunteer-opportunities">
    <h2 class="text-xl">{{ __('sanabel.volunteer_path.opportunities_title') }}</h2>

    @if (! $path['registrationOpen'])
        <p class="card mt-4 text-sm" style="color: var(--text-muted);" data-testid="volunteer-opportunities-closed">{{ __('sanabel.volunteer_path.opportunities_closed') }}</p>
    @elseif ($path['opportunities']->isEmpty())
        <p class="card mt-4 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer_path.opportunities_none') }}</p>
    @else
        <div class="mt-4 grid gap-3 sm:grid-cols-2">
            @foreach ($path['opportunities'] as $opportunity)
                <article class="card" data-testid="volunteer-opportunity">
                    <h3 class="text-base leading-snug">{{ $opportunity->title_ar }}</h3>
                    <p class="mt-1 text-sm" style="color: var(--text-muted);">
                        {{ $opportunity->place_ar }} — {{ $opportunity->region?->name_ar }}
                    </p>
                    <p class="tabular mt-1 text-sm">
                        {{ $opportunity->starts_at->format('Y-m-d H:i') }} – {{ $opportunity->ends_at->format('Y-m-d H:i') }}
                    </p>
                    @if ($opportunity->skill)
                        <p class="mt-1 text-sm">{{ __('sanabel.volunteer_opportunity.skill') }}: {{ $opportunity->skill }}</p>
                    @endif
                    <p class="mt-2 text-sm font-semibold" style="color: var(--accent);">
                        {{ __('sanabel.volunteer_opportunity.seats_left', ['count' => max(0, $opportunity->seats - $opportunity->accepted_count)]) }}
                    </p>
                </article>
            @endforeach
        </div>
    @endif

    @if ($path['registrationOpen'] && $actions)
        <a href="{{ route('volunteer.opportunities') }}" class="btn-secondary mt-4 inline-flex no-underline">
            {{ __('sanabel.volunteer_path.opportunities_all') }}
        </a>
    @endif
</section>

{{-- (3) The path's campaigns and initiatives open to giving, as cards. --}}
<section id="campaigns" class="mt-10 scroll-mt-24" data-testid="volunteer-campaigns">
    <h2 class="text-xl">{{ __('sanabel.volunteer_path.campaigns_title') }}</h2>

    @if ($path['campaigns']->isEmpty())
        <p class="card mt-4 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer_path.campaigns_none') }}</p>
    @else
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            @foreach ($path['campaigns'] as $campaign)
                <x-campaign-card :campaign="$campaign" compact />
            @endforeach
        </div>
    @endif
</section>

{{-- (4) The path's support campaign, when the association has named one. --}}
@if ($path['supportCampaign'] && $actions)
    <section id="support" class="card mt-10 scroll-mt-24 text-center" data-testid="volunteer-support">
        <h2 class="text-xl">{{ __('sanabel.volunteer_path.support_title') }}</h2>
        <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">
            {{ __('sanabel.volunteer_path.support_help') }}
        </p>
        <a href="{{ route('campaign.public', $path['supportCampaign']) }}" class="btn-primary mt-4 inline-flex no-underline"
           data-testid="volunteer-support-button">
            {{ __('sanabel.volunteer_path.support') }}
        </a>
    </section>
@endif
