{{--
    T-489 — فرص التطوع: the public list. A place and a time, never a name,
    never a family's address (ت19).
--}}
<div class="mx-auto max-w-3xl" dir="rtl">
    <h1 class="text-2xl">{{ __('sanabel.volunteer_opportunity.public_title') }}</h1>
    <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">{{ __('sanabel.volunteer_opportunity.public_lead') }}</p>

    @if ($error)
        <div class="alert-danger mt-4" role="alert">{{ $error }}</div>
    @endif

    @if ($notice)
        <div class="alert-success mt-4" role="status">{{ $notice }}</div>
    @endif

    @guest
        <p class="mt-4 flex flex-wrap gap-3 text-sm">
            <a href="{{ route('login') }}" class="btn-secondary no-underline">{{ __('sanabel.volunteer_opportunity.sign_in_to_apply') }}</a>
            <a href="{{ route('volunteer.join') }}" class="btn-primary no-underline">{{ __('sanabel.volunteer_opportunity.join_to_apply') }}</a>
        </p>
    @else
        @if (! $volunteer)
            <p class="mt-4 text-sm">
                <a href="{{ route('volunteer.join') }}" class="btn-primary no-underline">{{ __('sanabel.volunteer_opportunity.join_to_apply') }}</a>
            </p>
        @elseif (! $mayApply)
            <p class="mt-4 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer_opportunity.wait_acceptance') }}</p>
        @endif
    @endguest

    <div class="mt-6 space-y-4">
        @forelse ($opportunities as $opportunity)
            <article class="card" wire:key="opportunity-{{ $opportunity->id }}">
                <h2 class="text-lg">{{ $opportunity->title_ar }}</h2>
                <p class="mt-1 text-sm" style="color: var(--text-muted);">
                    {{ $opportunity->place_ar }} — {{ $opportunity->region?->name_ar }}
                </p>
                <p class="tabular mt-1 text-sm">
                    {{ $opportunity->starts_at->format('Y-m-d H:i') }} – {{ $opportunity->ends_at->format('Y-m-d H:i') }}
                </p>
                @if ($opportunity->skill)
                    <p class="mt-1 text-sm">{{ __('sanabel.volunteer_opportunity.skill') }}: {{ $opportunity->skill }}</p>
                @endif
                @if ($opportunity->description_ar)
                    <p class="mt-2 text-sm leading-relaxed">{{ $opportunity->description_ar }}</p>
                @endif
                <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                    <span class="text-sm">{{ __('sanabel.volunteer_opportunity.seats_left', ['count' => max(0, $opportunity->seats - $opportunity->accepted_count)]) }}</span>

                    @if ($mayApply)
                        @if (in_array($opportunity->id, $appliedTo, true))
                            <span class="badge">{{ __('sanabel.volunteer_opportunity.already_applied') }}</span>
                        @else
                            <button type="button" class="btn-primary" wire:click="apply({{ $opportunity->id }})" wire:loading.attr="disabled">
                                {{ __('sanabel.volunteer_opportunity.apply') }}
                            </button>
                        @endif
                    @endif
                </div>
            </article>
        @empty
            <p class="card text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer_opportunity.none') }}</p>
        @endforelse
    </div>

    <div class="mt-6">{{ $opportunities->links() }}</div>
</div>
