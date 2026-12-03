{{--
    T-339 — «رقم الجوال لازم يكون فيه مفتاح الدولة والرقم حتى ما يصير تعارض»,
    3 December.

    One field, holding the number in full. Not two — a code box and a number
    box — because what is stored is one string, and two boxes that must be
    read together are two boxes that can disagree. The picker writes the code
    into the front of the field and leaves the cursor after it.

    It serves a plain form and a Livewire one alike: the picker sets the
    input's value and dispatches `input`, which is the event a browser sends
    and the event Livewire listens for. So `wire:model` on the same field
    works without this component knowing it is there.

    The third place a country list was needed, which is what makes it a
    component rather than a fourth copy (the project's rule of three).
--}}
@props([
    'name',
    'id' => null,
    'label' => null,
    'value' => '',
    'help' => null,
    'required' => false,
])

@php
    $id = $id ?: 'phone-'.$name;
    $codes = app(App\Services\CallingCodes::class)->all();
    $default = '+'.ltrim((string) config('sanabel.default_dial', '963'), '+');
@endphp

<div>
    @if ($label)
        <label class="field-label" for="{{ $id }}">{{ $label }}</label>
    @endif

    <div class="flex items-stretch gap-2" x-data="{
        open: false,
        q: '',
        countries: @js($codes),
        get matches() {
            const q = this.q.trim().toLowerCase();

            return q === ''
                ? this.countries
                : this.countries.filter((c) =>
                    c.name.toLowerCase().includes(q)
                    || c.dial.includes(q)
                    || c.iso.toLowerCase().includes(q));
        },
        pick(c) {
            const field = this.$refs.number;

            // Whatever code was there is replaced, not stacked in front of.
            const rest = field.value.replace(/^\s*\+?\d{1,4}[\s-]*/, '');

            field.value = c.dial + ' ' + rest.trim();
            field.dispatchEvent(new Event('input', { bubbles: true }));

            this.open = false;
            this.q = '';
            field.focus();
        },
    }">
        <div class="relative shrink-0">
            <button
                type="button"
                class="field flex h-full items-center gap-1.5 !px-3"
                @click="open = ! open; if (open) $nextTick(() => $refs.search.focus())"
                :aria-expanded="open"
                aria-label="{{ __('sanabel.gift.country_search') }}"
            >
                <span class="tabular text-sm font-medium" dir="ltr">{{ $default }}</span>
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                </svg>
            </button>

            <div
                x-show="open"
                x-cloak
                @click.outside="open = false"
                @keydown.escape.window="open = false"
                class="card absolute z-30 mt-1 w-72 max-w-[85vw] !rounded-xl !p-2 shadow-lg"
            >
                <input x-ref="search" x-model="q" type="search" class="field"
                       placeholder="{{ __('sanabel.gift.country_search') }}">

                <ul class="mt-2 max-h-60 overflow-y-auto" role="listbox">
                    <template x-for="c in matches" :key="c.iso">
                        <li>
                            <button type="button" @click="pick(c)"
                                    class="flex w-full items-center justify-between gap-3 rounded-lg px-2 py-1.5 text-sm hover:bg-black/5 dark:hover:bg-white/10">
                                <span x-text="c.name" class="truncate"></span>
                                <span x-text="c.dial" class="tabular shrink-0 text-xs" dir="ltr"
                                      style="color: var(--text-muted);"></span>
                            </button>
                        </li>
                    </template>
                </ul>

                <p x-show="matches.length === 0" x-cloak class="px-2 py-3 text-center text-xs"
                   style="color: var(--text-muted);">
                    {{ __('sanabel.gift.country_none') }}
                </p>
            </div>
        </div>

        <input
            x-ref="number"
            id="{{ $id }}"
            name="{{ $name }}"
            type="tel"
            dir="ltr"
            inputmode="tel"
            autocomplete="tel"
            value="{{ old($name, $value) }}"
            placeholder="{{ $default }} 931 234 567"
            @required($required)
            {{ $attributes->merge(['class' => 'field w-full']) }}
        >
    </div>

    @if ($help)
        <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ $help }}</p>
    @endif
</div>
