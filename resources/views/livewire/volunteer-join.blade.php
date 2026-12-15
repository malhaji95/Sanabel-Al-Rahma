{{--
    T-487 — المسار التطوعي, ت17: «يسجل المتطوع اسمه وهاتفه برمز تحقق ومنطقته
    وقريته ومهاراته وتوافره وإمكان تنقله، مع إتاحة المهنة والخبرة والمؤهل
    والتفرغ الأسبوعي والشهري للفرز».

    The phone code is asked for on the volunteer's own page, once the profile
    exists: a code sent before then would be a code for nobody.
--}}
<div class="mx-auto max-w-xl" dir="rtl">
    <h1 class="text-2xl">{{ __('sanabel.volunteer.join_title') }}</h1>
    <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">{{ __('sanabel.volunteer.join_lead') }}</p>

    <x-form-errors />

    @if ($error)
        <div class="alert-danger mt-4" role="alert">{{ $error }}</div>
    @endif

    <form wire:submit="submit" class="card mt-6 space-y-5">
        @auth
            <p class="text-sm">{{ __('sanabel.volunteer.join_as', ['name' => auth()->user()->name]) }}</p>
        @else
            <p class="text-xs" style="color: var(--text-muted);">
                <a href="{{ route('login') }}">{{ __('sanabel.volunteer.have_account') }}</a>
            </p>

            <div>
                <label class="field-label" for="vol-name">{{ __('sanabel.user.name') }}</label>
                <input id="vol-name" type="text" wire:model="name" class="field" required autocomplete="name">
            </div>

            <div>
                <label class="field-label" for="vol-email">{{ __('sanabel.user.email') }}</label>
                <input id="vol-email" type="email" wire:model="email" class="field" dir="ltr" required autocomplete="email">
            </div>

            <div>
                <label class="field-label" for="vol-password">{{ __('sanabel.user.password') }}</label>
                <input id="vol-password" type="password" wire:model="password" class="field" required autocomplete="new-password">
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.auth.password_help') }}</p>
            </div>

            <div>
                <label class="field-label" for="vol-password-confirmation">{{ __('sanabel.auth.password_confirm') }}</label>
                <input id="vol-password-confirmation" type="password" wire:model="password_confirmation" class="field" required autocomplete="new-password">
            </div>
        @endauth

        <x-phone-field
            name="phone"
            id="vol-phone"
            wire:model="phone"
            required
            :label="__('sanabel.volunteer.phone')"
            :help="__('sanabel.volunteer.phone_help')"
        />

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="field-label" for="vol-area">{{ __('sanabel.volunteer.area') }}</label>
                <select id="vol-area" wire:model.live="area_id" class="field" required>
                    <option value="">{{ __('sanabel.volunteer.choose') }}</option>
                    @foreach ($areas as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="field-label" for="vol-locality">{{ __('sanabel.volunteer.locality') }}</label>
                <select id="vol-locality" wire:model="region_id" class="field" required @disabled($localities->isEmpty())>
                    <option value="">{{ __('sanabel.volunteer.choose') }}</option>
                    @foreach ($localities as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div>
            <label class="field-label" for="vol-birth-year">{{ __('sanabel.volunteer.birth_year') }}</label>
            <input id="vol-birth-year" type="number" inputmode="numeric" wire:model="birth_year" class="field tabular" required>
        </div>

        <fieldset>
            <legend class="field-label">{{ __('sanabel.volunteer.skills') }}</legend>
            <p class="mb-2 text-xs" style="color: var(--text-muted);">{{ __('sanabel.volunteer.skills_help') }}</p>
            <div class="grid grid-cols-2 gap-2">
                @foreach ($catalog as $skill)
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" wire:model="skills" value="{{ $skill }}">
                        <span>{{ $skill }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <fieldset>
            <legend class="field-label">{{ __('sanabel.volunteer.availability') }}</legend>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach ($weekdays as $day => $label)
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" wire:model="availability" value="{{ $day }}">
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" wire:model="can_travel">
            <span>{{ __('sanabel.volunteer.can_travel') }}</span>
        </label>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="field-label" for="vol-weekly">{{ __('sanabel.volunteer.weekly_hours') }}
                    <span class="font-normal" style="color: var(--text-muted);">{{ __('sanabel.volunteer.optional') }}</span></label>
                <input id="vol-weekly" type="number" min="0" inputmode="numeric" wire:model="weekly_hours" class="field tabular">
            </div>
            <div>
                <label class="field-label" for="vol-monthly">{{ __('sanabel.volunteer.monthly_hours') }}
                    <span class="font-normal" style="color: var(--text-muted);">{{ __('sanabel.volunteer.optional') }}</span></label>
                <input id="vol-monthly" type="number" min="0" inputmode="numeric" wire:model="monthly_hours" class="field tabular">
            </div>
        </div>

        @foreach (['profession', 'qualification'] as $field)
            <div>
                <label class="field-label" for="vol-{{ $field }}">{{ __('sanabel.volunteer.'.$field) }}
                    <span class="font-normal" style="color: var(--text-muted);">{{ __('sanabel.volunteer.optional') }}</span></label>
                <input id="vol-{{ $field }}" type="text" wire:model="{{ $field }}" class="field">
            </div>
        @endforeach

        <div>
            <label class="field-label" for="vol-experience">{{ __('sanabel.volunteer.experience') }}
                <span class="font-normal" style="color: var(--text-muted);">{{ __('sanabel.volunteer.optional') }}</span></label>
            <textarea id="vol-experience" wire:model="experience" rows="3" class="field"></textarea>
        </div>

        <label class="flex items-start gap-2 text-sm leading-relaxed">
            <input type="checkbox" wire:model="consent" class="mt-1">
            <span>
                {{ __('sanabel.volunteer.consent') }}
                <a href="{{ url('/privacy') }}" target="_blank" rel="noopener">{{ __('sanabel.volunteer.consent_privacy') }}</a>.
            </span>
        </label>

        <button type="submit" class="btn-primary w-full" wire:loading.attr="disabled">{{ __('sanabel.volunteer.submit') }}</button>
    </form>
</div>
