{{--
    T-487 — صفحة المتطوع: حالة الطلب وسببه، والتحقق من الهاتف، والمهارات
    كما اعتمدها مسؤول البيانات. T-489 — وطلباته وساعاته.
--}}
<div class="mx-auto max-w-2xl" dir="rtl">
    <h1 class="text-2xl">{{ __('sanabel.volunteer.my_page') }}</h1>
    <p class="mt-2 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer.my_page_lead') }}</p>

    @if (session('status'))
        <div class="alert-success mt-4" role="status">{{ session('status') }}</div>
    @endif

    <x-form-errors />

    @if ($error)
        <div class="alert-danger mt-4" role="alert">{{ $error }}</div>
    @endif

    @if ($notice)
        <div class="alert-success mt-4" role="status">{{ $notice }}</div>
    @endif

    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.volunteer.status') }}</h2>
        <p class="mt-2">
            <span class="badge">{{ __('sanabel.volunteer.statuses.'.$volunteer->status) }}</span>
        </p>
        @if ($volunteer->decision_reason_ar)
            <p class="mt-2 text-sm"><span style="color: var(--text-muted);">{{ __('sanabel.volunteer.decision_reason') }}:</span> {{ $volunteer->decision_reason_ar }}</p>
        @endif
    </section>

    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.volunteer.phone_section') }}</h2>

        @if ($volunteer->phoneVerified())
            <p class="mt-2 text-sm">{{ __('sanabel.volunteer.phone_verified') }}</p>
        @else
            <p class="mt-2 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer.phone_unverified') }}</p>

            @if ($canText)
                <div class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <button type="button" wire:click="sendCode" class="btn-secondary" wire:loading.attr="disabled">{{ __('sanabel.volunteer.send_code') }}</button>

                    <form wire:submit="verifyCode" class="flex flex-1 items-end gap-2">
                        <div class="flex-1">
                            <label class="field-label" for="vol-code">{{ __('sanabel.volunteer.code') }}</label>
                            <input id="vol-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6"
                                   wire:model="code" class="field tabular" dir="ltr">
                        </div>
                        <button type="submit" class="btn-primary">{{ __('sanabel.volunteer.verify') }}</button>
                    </form>
                </div>
            @else
                <p class="mt-2 text-sm">{{ __('sanabel.volunteer.will_call') }}</p>
            @endif
        @endif
    </section>

    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.volunteer.skills_section') }}</h2>

        @forelse ($volunteer->skills as $skill)
            <div class="mt-2 flex items-center justify-between gap-3 text-sm">
                <span>{{ $skill->skill }}</span>
                <span style="color: var(--text-muted);">
                    @if ($skill->verified_at && $skill->valid_until)
                        {{ __('sanabel.volunteer.skill_verified_until', ['date' => $skill->valid_until->format('Y-m-d')]) }}
                    @elseif ($skill->verified_at)
                        {{ __('sanabel.volunteer.skill_verified') }}
                    @else
                        {{ __('sanabel.volunteer.skill_pending') }}
                    @endif
                </span>
            </div>
        @empty
            <p class="mt-2 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer.no_skills') }}</p>
        @endforelse
    </section>

    {{-- T-489 — the volunteer's own applications, and their hours. --}}
    <section class="card mt-6">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-base">{{ __('sanabel.volunteer_opportunity.my_applications') }}</h2>
            @if (\App\Services\Features::enabled('volunteering'))
                <a href="{{ route('volunteer.opportunities') }}" class="text-sm">{{ __('sanabel.volunteer_opportunity.browse') }}</a>
            @endif
        </div>

        @forelse ($applications as $application)
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t pt-3 text-sm" style="border-color: var(--border);" wire:key="application-{{ $application->id }}">
                <div>
                    <p class="font-medium">{{ $application->opportunity?->title_ar }}</p>
                    <p class="tabular" style="color: var(--text-muted);">
                        {{ $application->opportunity?->place_ar }} — {{ $application->opportunity?->region?->name_ar }}
                        · {{ $application->opportunity?->starts_at?->format('Y-m-d H:i') }}
                    </p>
                    @if ($application->opportunity?->status === 'cancelled')
                        <p>{{ __('sanabel.volunteer_opportunity.statuses.cancelled') }}</p>
                    @endif
                    @if ($application->reason_ar)
                        <p><span style="color: var(--text-muted);">{{ __('sanabel.volunteer_opportunity.reason') }}:</span> {{ $application->reason_ar }}</p>
                    @endif
                </div>
                <div class="flex items-center gap-2">
                    <span class="badge">{{ __('sanabel.volunteer_opportunity.application_statuses.'.$application->status) }}</span>
                    @if ($application->status === 'pending' || ($application->status === 'accepted' && $application->opportunity && ! $application->opportunity->hasStarted()))
                        <button type="button" class="btn-secondary !py-1 text-xs" wire:click="withdraw({{ $application->id }})"
                                wire:confirm="{{ __('sanabel.volunteer_opportunity.withdraw') }}?">{{ __('sanabel.volunteer_opportunity.withdraw') }}</button>
                    @endif
                </div>
            </div>
        @empty
            <p class="mt-2 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer_opportunity.no_applications') }}</p>
        @endforelse
    </section>

    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.volunteer_opportunity.my_hours') }}</h2>

        @forelse ($hours as $row)
            <div class="tabular mt-2 flex items-center justify-between gap-3 text-sm" wire:key="hours-{{ $row->id }}">
                <span>{{ $row->started_at->format('Y-m-d H:i') }} – {{ $row->ended_at->format('H:i') }} · {{ $row->hoursLabel() }}</span>
                <span style="color: var(--text-muted);">{{ __('sanabel.volunteer_opportunity.hours_statuses.'.$row->status) }}</span>
            </div>
        @empty
            <p class="mt-2 text-sm" style="color: var(--text-muted);">{{ __('sanabel.volunteer_opportunity.no_hours') }}</p>
        @endforelse

        <p class="mt-3 text-sm font-medium">
            {{ __('sanabel.volunteer_opportunity.approved_total', ['hours' => rtrim(rtrim(number_format($approvedMinutes / 60, 1, '.', ''), '0'), '.')]) }}
        </p>
    </section>
</div>
