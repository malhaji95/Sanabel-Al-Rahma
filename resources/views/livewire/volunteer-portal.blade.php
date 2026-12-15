{{--
    T-487 — صفحة المتطوع: حالة الطلب وسببه، والتحقق من الهاتف، والمهارات
    كما اعتمدها مسؤول البيانات. T-489 adds the applications and the hours.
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
</div>
