{{--
    T-242 — the gift page, in the association's own ten steps.

    One card to begin with and another on a button; each card carries its own
    destination, design, two names, number, amount, whether the amount is
    shown, and whether it goes now or at an hour. Under them, the one transfer
    that pays for all of them — the same transfer, the same reference, the
    same verification as every other donation here.
--}}
{{--
    T-334 — the country list is rendered once here and read by every card's
    picker below. Two hundred and forty-four rows repeated per card would be
    the same list downloaded three times.
--}}
<div class="mx-auto max-w-2xl" x-data="{ countries: @js($callingCodes), preview: null }">
    <h1 class="text-xl">{{ __('sanabel.gift.page_title') }}</h1>
    <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">
        {{ __('sanabel.gift.page_body') }}
    </p>

    @if ($notice)
        <div class="card mt-5 text-center" x-data x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))">
            <p class="font-medium" style="color: var(--accent);">{{ $notice }}</p>

            @if ($thanks)
                <p class="mt-3 text-sm leading-loose">{{ __('sanabel.public.thanks_blessing') }}</p>
            @endif

            {{-- T-262 — the receipt for what was just given, at its own
                 address. Opened in a new tab so a donor who is still on the
                 page does not lose it. --}}
            @if ($receiptUrl)
                <a href="{{ $receiptUrl }}" target="_blank" rel="noopener"
                   class="btn-secondary mt-4 inline-block no-underline">
                    {{ __('sanabel.donation_receipt.open') }}
                </a>
            @endif

        </div>
    @endif

    @if ($error)
        <p class="mt-4 text-sm text-red-600 dark:text-red-400" x-data x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))">{{ $error }}</p>
    @endif

    {{-- T-335 — كل سبب رفض, مجموعاً في مكان يُرى. --}}
    <x-form-errors />

    @if ($designs->isEmpty())
        {{-- The designs are the association's own artwork. Until they upload
             one there is no card to give, and a page that pretends otherwise
             would issue a gift with nothing on it. --}}
        <p class="card mt-5 text-sm">{{ __('sanabel.gift.no_designs') }}</p>
    @else
        <form wire:submit="record" class="mt-5 space-y-5">
            @foreach ($cards as $i => $card)
                <div class="card space-y-4" wire:key="gift-card-{{ $i }}">
                    <div class="flex items-center justify-between">
                        <h2 class="font-medium">{{ __('sanabel.gift.card_no', ['no' => $i + 1]) }}</h2>

                        @if (count($cards) > 1)
                            <button type="button" wire:click="removeCard({{ $i }})"
                                    class="text-xs text-red-600 dark:text-red-400">
                                {{ __('sanabel.gift.remove_card') }}
                            </button>
                        @endif
                    </div>

                    {{-- ١ — إهداء عام أو إهداء مخصص لمشروع --}}
                    <div>
                        <span class="field-label">{{ __('sanabel.gift.destination') }}</span>
                        <div class="mt-1 flex flex-wrap gap-4 text-sm">
                            <label class="flex items-center gap-2">
                                <input type="radio" value="general" wire:model.live="cards.{{ $i }}.kind">
                                {{ __('sanabel.gift.general') }}
                            </label>
                            <label class="flex items-center gap-2">
                                <input type="radio" value="project" wire:model.live="cards.{{ $i }}.kind">
                                {{ __('sanabel.gift.to_project') }}
                            </label>
                        </div>
                    </div>

                    {{-- ٣ — اختيار المشروع عند الإهداء المخصص --}}
                    @if (($card['kind'] ?? 'general') === 'project')
                        <div>
                            <label class="field-label" for="gift-project-{{ $i }}">{{ __('sanabel.gift.project') }}</label>
                            <select id="gift-project-{{ $i }}" wire:model="cards.{{ $i }}.campaign_id" class="field">
                                <option value="">{{ __('sanabel.gift.choose_project') }}</option>
                                @foreach ($projects as $id => $title)
                                    <option value="{{ $id }}">{{ $title }}</option>
                                @endforeach
                            </select>
                            @error("cards.$i.campaign_id")
                                <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    {{-- ٢ — اختيار بطاقة الإهداء من التصاميم المعتمدة --}}
                    <div>
                        <span class="field-label">{{ __('sanabel.gift.card') }}</span>
                        {{--
                            T-334 — «لازم عند الاختيار يكون في border واضح اكتر
                            انه تم اختيار البطاقة المحددة», and a button to look
                            at a card before choosing it.

                            The chosen one is said three ways, not one: a thick
                            ring in the accent colour, a tick in its corner, and
                            `aria-checked` for a reader that sees no colour at
                            all. A two-pixel difference in a border was the
                            whole signal before, and on a phone in daylight it
                            was no signal.
                        --}}
                        {{--
                            T-381 — «عند اختيار إهداء عام، تظهر بطاقات الإهداء
                            العام فقط», 8 December. «الهدف إنه ما نشتت
                            المستخدم بعرض جميع البطاقات».

                            Filtered here rather than in a second query: the
                            list is small, every card on the page would ask
                            for its own, and the giver may hold two cards of
                            different kinds in one basket. A card marked for
                            both kinds is drawn either way, which is what
                            every card written before this column is.
                        --}}
                        @php
                            $suited = $designs->filter(
                                fn ($design) => $design->suits($card['kind'] ?? 'general')
                            );
                        @endphp

                        @if ($suited->isEmpty())
                            <p class="mt-2 text-sm" style="color: var(--text-muted);">
                                {{ __('sanabel.gift.no_cards_for_kind') }}
                            </p>
                        @endif

                        <div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-3">
                            @foreach ($suited as $design)
                                @php
                                    $isChosen = (int) ($card['gift_card_id'] ?? 0) === $design->id;
                                @endphp

                                <div class="relative">
                                    <label
                                        role="radio"
                                        aria-checked="{{ $isChosen ? 'true' : 'false' }}"
                                        @class([
                                            'block cursor-pointer overflow-hidden rounded-xl p-1 text-center text-xs transition',
                                            'ring-4 ring-offset-2' => $isChosen,
                                            'ring-1' => ! $isChosen,
                                        ])
                                        style="--tw-ring-color: {{ $isChosen ? 'var(--accent)' : 'var(--border)' }};
                                               --tw-ring-offset-color: var(--card);"
                                    >
                                        <input type="radio" class="sr-only" value="{{ $design->id }}"
                                               wire:model.live="cards.{{ $i }}.gift_card_id">

                                        @if ($design->imageUrl())
                                            <img src="{{ $design->imageUrl() }}" alt="{{ $design->name_ar }}"
                                                 class="h-24 w-full rounded-lg object-cover">
                                        @endif

                                        <span @class(['mt-1 block', 'font-bold' => $isChosen])>{{ $design->name_ar }}</span>
                                    </label>

                                    @if ($isChosen)
                                        <span class="pointer-events-none absolute end-2 top-2 flex h-6 w-6 items-center justify-center rounded-full text-white shadow"
                                              style="background: var(--accent);"
                                              aria-hidden="true">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7" />
                                            </svg>
                                        </span>
                                    @endif

                                    {{-- A look at the card before it is chosen. --}}
                                    @if ($design->imageUrl())
                                        <button type="button"
                                                class="btn-secondary mt-1 w-full !px-2 !py-1 text-[11px]"
                                                @click="preview = { src: @js($design->imageUrl()), name: @js($design->name_ar) }">
                                            {{ __('sanabel.gift.card_preview') }}
                                        </button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        @error("cards.$i.gift_card_id")
                            <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror

                        {{--
                            T-264 — «يقدر ينتقل بين بنرين, لأنه كل عبارة
                            بتكون عندنا بلونين», 8 November.

                            Shown only for a design that has a second colour,
                            so a phrase with one picture looks exactly as it
                            did. The two are drawn side by side, as on the
                            page the association sent us.
                        --}}
                        @php
                            $chosen = $designs->firstWhere('id', (int) ($card['gift_card_id'] ?? 0));
                        @endphp

                        @if ($chosen?->hasAlternate())
                            <div class="mt-3">
                                <span class="field-label">{{ __('sanabel.gift.card_colour') }}</span>
                                <div class="mt-2 grid grid-cols-2 gap-3 sm:max-w-xs">
                                    @foreach (['a', 'b'] as $variant)
                                        <label class="cursor-pointer overflow-hidden rounded-xl border p-1 text-center text-xs"
                                               style="border-color: {{ ($card['card_variant'] ?? 'a') === $variant ? 'var(--accent)' : 'var(--border)' }};">
                                            <input type="radio" class="sr-only" value="{{ $variant }}"
                                                   wire:model.live="cards.{{ $i }}.card_variant">
                                            <img src="{{ $chosen->imageUrlFor($variant) }}"
                                                 alt="{{ $chosen->variantLabel($variant) ?? $chosen->name_ar }}"
                                                 class="h-24 w-full rounded-lg object-cover">
                                            <span class="mt-1 block">
                                                {{ $chosen->variantLabel($variant) ?? __('sanabel.gift.card_colour_'.$variant) }}
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>

                    {{-- ٤ — اسم المُهدي واسم المُهدى إليه ورقم الهاتف مع مفتاح الدولة --}}
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="field-label" for="gift-giver-{{ $i }}">{{ __('sanabel.gift.giver') }}</label>
                            <input id="gift-giver-{{ $i }}" type="text" wire:model="cards.{{ $i }}.giver_name_ar" class="field">
                            @error("cards.$i.giver_name_ar")
                                <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label class="field-label" for="gift-recipient-{{ $i }}">{{ __('sanabel.gift.recipient') }}</label>
                            <input id="gift-recipient-{{ $i }}" type="text" wire:model="cards.{{ $i }}.recipient_name_ar" class="field">
                            @error("cards.$i.recipient_name_ar")
                                <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-3">
                        <div>
                            <span class="field-label">{{ __('sanabel.gift.country_code') }}</span>

                            {{--
                                T-334 — «مفتاح الدولة يكون Dropdown menu مع خيار
                                البحث من كافة الدول».

                                The search reads the Arabic name, the code and
                                the two-letter one, so «سوريا» and «963» and
                                «SY» all find the same row.
                            --}}
                            <div class="relative" x-data="{
                                open: false,
                                q: '',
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
                                    $wire.set('cards.{{ $i }}.recipient_country_code', c.dial);
                                    this.open = false;
                                    this.q = '';
                                },
                            }">
                                <button
                                    type="button"
                                    id="gift-key-{{ $i }}"
                                    class="field flex w-full items-center justify-between gap-2 text-start"
                                    @click="open = ! open; if (open) $nextTick(() => $refs.search.focus())"
                                    :aria-expanded="open"
                                >
                                    <span class="tabular font-medium" dir="ltr">
                                        {{ $card['recipient_country_code'] ?: '—' }}
                                    </span>

                                    @php
                                        $sole = app(App\Services\CallingCodes::class)
                                            ->soleCountryFor((string) ($card['recipient_country_code'] ?? ''));
                                    @endphp

                                    @if ($sole)
                                        <span class="truncate text-xs" style="color: var(--text-muted);">{{ $sole }}</span>
                                    @endif

                                    <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                    </svg>
                                </button>

                                <div
                                    x-show="open"
                                    x-cloak
                                    @click.outside="open = false"
                                    @keydown.escape.window="open = false"
                                    class="card absolute z-30 mt-1 w-72 max-w-[90vw] !rounded-xl !p-2 shadow-lg"
                                >
                                    <input
                                        x-ref="search"
                                        x-model="q"
                                        type="search"
                                        class="field"
                                        placeholder="{{ __('sanabel.gift.country_search') }}"
                                    >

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
                            @error("cards.$i.recipient_country_code")
                                <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="sm:col-span-2">
                            <label class="field-label" for="gift-phone-{{ $i }}">{{ __('sanabel.gift.phone') }}</label>
                            <input id="gift-phone-{{ $i }}" type="tel" dir="ltr"
                                   wire:model="cards.{{ $i }}.recipient_phone" class="field tabular">
                            @error("cards.$i.recipient_phone")
                                <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    {{-- ٥ — مبلغ جاهز أو مبلغ مخصص --}}
                    <div>
                        <label class="field-label" for="gift-amount-{{ $i }}">{{ __('sanabel.gift.amount') }}</label>

                        @if ($amounts !== [])
                            <div class="mb-2 flex flex-wrap gap-2">
                                @foreach ($amounts as $ready)
                                    <button type="button" class="btn-secondary tabular text-xs"
                                            wire:click="$set('cards.{{ $i }}.amount', {{ $ready }})">
                                        {{ number_format($ready) }}
                                    </button>
                                @endforeach
                            </div>
                        @endif

                        <input id="gift-amount-{{ $i }}" type="number" min="1" dir="ltr"
                               wire:model.live="cards.{{ $i }}.amount" class="field tabular"
                               placeholder="{{ __('sanabel.gift.custom_amount') }}">
                        @error("cards.$i.amount")
                            <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- ٦ — إظهار المبلغ للمُهدى إليه أو إخفاؤه --}}
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" wire:model="cards.{{ $i }}.show_amount">
                        {{ __('sanabel.gift.show_amount') }}
                    </label>

                    {{-- T-469 — the card's link to the recipient by SMS: off unless
                         ticked, and not offered while the gateway is off. --}}
                    @if ($recipientSmsOn)
                        <div>
                            <label class="flex items-center gap-2 text-sm">
                                <input type="checkbox" wire:model="cards.{{ $i }}.sms_to_recipient">
                                {{ __('sanabel.gift.sms_to_recipient') }}
                            </label>
                            <p class="mt-1 text-xs" style="color: var(--text-muted);">
                                {{ __('sanabel.gift.sms_to_recipient_help') }}
                            </p>
                            @error("cards.$i.sms_to_recipient")
                                <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    {{-- ٨ — إهداء مباشر أو مجدول بتاريخ ووقت --}}
                    <div>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" wire:model.live="cards.{{ $i }}.schedule">
                            {{ __('sanabel.gift.schedule') }}
                        </label>

                        {{-- T-244 — the reminder at the hour goes to an account,
                             and a guest has none. Said here, before the box is
                             ticked, rather than after the form is filled. --}}
                        @unless (auth()->user()?->givesAsThemselves())
                            <p class="mt-1 text-xs" style="color: var(--text-muted);">
                                {{ __('sanabel.gift.schedule_needs_account') }}
                            </p>
                        @endunless

                        @if ($card['schedule'] ?? false)
                            <input type="datetime-local" dir="ltr" class="field mt-2"
                                   wire:model="cards.{{ $i }}.send_at">
                            @error("cards.$i.send_at")
                                <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        @else
                            <p class="mt-1 text-xs" style="color: var(--text-muted);">
                                {{ __('sanabel.gift.send_now_help') }}
                            </p>
                        @endif
                    </div>

                    {{--
                        T-334 — the card as it will arrive, once the giver has
                        filled it in. A Livewire action rather than a browser
                        one, so the names it shows are the names in the boxes
                        and not the ones from the last round trip.
                    --}}
                    <div class="border-t pt-4" style="border-color: var(--border);">
                        <button type="button" wire:click="previewFilled({{ $i }})"
                                class="btn-secondary w-full justify-center text-xs">
                            {{ __('sanabel.gift.preview_filled_button') }}
                        </button>
                    </div>
                </div>
            @endforeach

            {{-- ٧ — أكثر من بطاقة إهداء ضمن العملية نفسها --}}
            <button type="button" wire:click="addCard" class="btn-secondary w-full justify-center">
                {{ __('sanabel.gift.add_card') }}
            </button>

            <div class="card space-y-4">
                <p class="flex items-center justify-between font-medium">
                    <span>{{ __('sanabel.gift.total') }}</span>
                    <span class="tabular">{{ number_format($this->total) }}</span>
                </p>

                {{-- No automatic transfers exist: a human moves the money and
                     the system records it (rule 7). --}}
                @if ($transferWallet)
                    <x-transfer-wallet :wallet="$transferWallet" />
                @else
                    <p class="text-sm" style="color: var(--text-muted);">{{ __('sanabel.transfer.none') }}</p>
                @endif

                {{-- T-434 — read before the transfer, not after. --}}
                <x-refund-policy />

                @unless (auth()->user()?->givesAsThemselves())
                    <div>
                        <label class="field-label" for="gift-name">{{ __('sanabel.donation.donor') }}</label>
                        <input id="gift-name" type="text" wire:model="name" class="field">
                        @error('name')
                            <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="field-label" for="gift-donor-phone">
                            {{ __('sanabel.donor.phone') }}
                            <span class="font-normal" style="color: var(--text-muted);">{{ __('sanabel.optional') }}</span>
                        </label>
                        {{-- T-339 — the code travels with the number. --}}
                        <x-phone-field
                            name="phone"
                            id="gift-donor-phone"
                            wire:model="phone"
                            class="field tabular w-full"
                        />
                        @error('phone')
                            <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                @endunless

                {{-- T-498 — the fees and the share, and what is paid in all. --}}
                <x-donation-extras :extras="$extras" id="gift-extras" />

                <div>
                    <label class="field-label" for="gift-ref">{{ __('sanabel.donation.transaction_ref') }}</label>
                    <input id="gift-ref" type="text" dir="ltr" wire:model="transactionRef" class="field tabular">
                    @error('transactionRef')
                        <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <x-ambassador-code-field id="gift-ambassador-code" />

                <div>
                    <label class="field-label" for="gift-receipt">{{ __('sanabel.donation.receipt_upload') }}</label>
                    <input id="gift-receipt" type="file" wire:model="receipt" class="field"
                           accept="image/*,application/pdf">
                    <p class="mt-1 text-xs" wire:loading wire:target="receipt">…</p>
                    @error('receipt')
                        <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                {{-- ٩ — the card is issued after the transfer is verified, and
                     the donor is told so here rather than discovering it. --}}
                {{-- T-469 — how the giver hears, said as it is for this giver. --}}
                <p class="text-xs leading-relaxed" style="color: var(--text-muted);">
                    @if (auth()->user()?->givesAsThemselves())
                        {{ __('sanabel.gift.issued_after_verification') }}
                    @elseif ($guestSmsOn)
                        {{ __('sanabel.gift.issued_after_verification_guest_sms') }}
                    @else
                        {{ __('sanabel.gift.issued_after_verification_guest') }}
                    @endif
                </p>

                <button type="submit" class="btn-primary w-full justify-center">
                    <span wire:loading.remove wire:target="record">{{ __('sanabel.gift.submit') }}</span>
                    <span wire:loading wire:target="record">…</span>
                </button>
            </div>
        </form>
    @endif

    {{--
        T-334 — a look at the artwork before it is chosen. The picture only:
        a card with nobody's name on it yet.
    --}}
    <div x-show="preview" x-cloak
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4"
         @click.self="preview = null" @keydown.escape.window="preview = null"
         role="dialog" aria-modal="true">
        <div class="card max-h-full w-full max-w-lg overflow-y-auto !p-4">
            <div class="flex items-center justify-between gap-3">
                <p class="font-medium" x-text="preview?.name"></p>
                <button type="button" class="btn-secondary !px-3 !py-1 text-xs" @click="preview = null">
                    {{ __('sanabel.public.close') }}
                </button>
            </div>

            <img :src="preview?.src" :alt="preview?.name" class="mt-3 h-auto w-full rounded-xl">
        </div>
    </div>

    {{--
        T-334 — and the card as it will arrive, with the names on it.

        The same words the recipient's own page prints, so this is the card
        and not a drawing of it. What is never shown here is what is never
        shown there: no telephone, no family, no file, and no amount the
        giver chose to hide.
    --}}
    @if ($previewCard !== null && isset($cards[$previewCard]))
        @php
            $pc = $cards[$previewCard];
            $pcDesign = $designs->firstWhere('id', (int) ($pc['gift_card_id'] ?? 0));
        @endphp

        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4"
             wire:click.self="closePreview" @keydown.escape.window="$wire.closePreview()"
             role="dialog" aria-modal="true">
            <div class="card max-h-full w-full max-w-md overflow-y-auto !p-0">
                <div class="flex items-center justify-between gap-3 p-4">
                    <p class="font-medium">{{ __('sanabel.gift.preview_filled') }}</p>
                    <button type="button" class="btn-secondary !px-3 !py-1 text-xs" wire:click="closePreview">
                        {{ __('sanabel.public.close') }}
                    </button>
                </div>

                <article class="m-4 mt-0 overflow-hidden rounded-2xl border"
                         style="border-color: var(--border);">
                    @if ($pcDesign?->imageUrlFor($pc['card_variant'] ?? 'a'))
                        {{-- T-462 — the name in the design's blank, as on the card. --}}
                        <div class="relative" style="container-type: inline-size;">
                            <img src="{{ $pcDesign->imageUrlFor($pc['card_variant'] ?? 'a') }}"
                                 alt="{{ $pcDesign->name_ar }}" class="h-auto w-full object-cover">

                            @if ($pcSlot = $pcDesign->nameSlotStyle($pc['recipient_name_ar'] ?? ''))
                                <span data-name-slot dir="auto"
                                      class="absolute text-center font-bold"
                                      style="{{ $pcSlot }} color: #1b1b1b;">{{ trim((string) $pc['recipient_name_ar']) }}</span>
                            @endif
                        </div>
                    @endif

                    <div class="space-y-4 p-6 text-center">
                        <h2 class="text-xl font-bold" style="color: var(--accent);">
                            {{ __('sanabel.gift.card_heading') }}
                        </h2>

                        <p class="leading-8">
                            {{ __('sanabel.gift.card_line', [
                                'giver' => trim((string) ($pc['giver_name_ar'] ?? '')) ?: '…',
                                'recipient' => trim((string) ($pc['recipient_name_ar'] ?? '')) ?: '…',
                            ]) }}
                        </p>

                        @if (($pc['show_amount'] ?? false) && filled($pc['amount'] ?? null))
                            <p class="tabular font-bold">
                                {{ __('sanabel.gift.card_amount', ['amount' => number_format((int) $pc['amount'])]) }}
                                {{ __('sanabel.currency.'.config('sanabel.currency').'.short') }}
                            </p>
                        @endif

                        <p class="text-sm" style="color: var(--text-muted);">
                            @php
                                $pcProject = $projects[(int) ($pc['campaign_id'] ?? 0)] ?? null;
                            @endphp

                            @if ($pcProject)
                                {{ __('sanabel.gift.card_project', ['project' => $pcProject]) }}
                            @else
                                {{ __('sanabel.gift.card_general') }}
                            @endif
                        </p>
                    </div>
                </article>
            </div>
        </div>
    @endif
</div>
