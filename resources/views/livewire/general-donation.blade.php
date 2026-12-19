{{--
    T-103 — one screen between a donor and giving. No file to pick, no basket,
    no reservation: an amount, the reference of the transfer they made, and
    the association's own wallet to make it to.

    The destination is the same wallet every other donation reaches. A
    household's account is never on this page, and the sentence under it says
    so rather than leaving a donor to assume.
--}}
<div class="mx-auto max-w-xl">
    {{-- T-335 — كل سبب رفض, مجموعاً في مكان يُرى. --}}
    <x-form-errors />
    {{-- T-367 — a visitor who pressed «تبرع الآن» on a campaign is told, before
         they transfer rather than after, that the money goes to it. Without
         this the page read as general giving and the campaign's bar stayed at
         zero while the association had the money in hand. --}}
    @if ($campaign)
        <h1 class="text-xl">{{ __('sanabel.donate_to.heading', ['campaign' => $campaign->title_ar]) }}</h1>
        <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">
            {{ __('sanabel.donate_to.help') }}
        </p>

        {{-- T-411 — the فزعة's remainder, for the same reason the family's is
             drawn: its card says «المتبقي» and this page was asking for a
             figure it had stopped showing. A door that stands open with no
             goal has no remainder, and says nothing rather than a zero. --}}
        @if ($campaignOffer)
            <p class="tabular mt-2 text-sm">
                <span style="color: var(--text-muted);">{{ __('sanabel.donate_to.campaign_remaining') }}:</span>
                <span class="font-bold">{{ number_format($campaignOffer) }}</span>
                <span style="color: var(--text-muted);">{{ \App\Services\Money::label($campaign->currency) }}</span>
            </p>
            <p class="mt-1 text-xs" style="color: var(--text-muted);">
                {{ __('sanabel.donate_to.amount_prefilled') }}
            </p>
        @endif
    {{-- T-370 — and the family, by the same route and for the same reason:
         without it the page read as general giving and that family's bar
         stayed where it was while the association held the money. --}}
    @elseif ($case)
        <h1 class="text-xl">{{ __('sanabel.donate_to.family_heading', ['file' => $case['file_number']]) }}</h1>
        <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">
            {{ __('sanabel.donate_to.family_help') }}
        </p>
        @if (filled($case['coverage_month_label'] ?? null))
            <p class="mt-1 text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.funding.covers_month', ['month' => $case['coverage_month_label']]) }}
            </p>
        @endif

        {{-- T-405 — «ماعم يظهر, مبلغ التبرع مثلا اللي يحتاج», 12 December.
             The card said it, this page asked for a figure without it. It is
             the figure the box below is filled with, and the sentence beside
             it says the box may be lowered. --}}
        @if ($offer)
            <p class="tabular mt-2 text-sm">
                <span style="color: var(--text-muted);">{{ __('sanabel.donate_to.family_remaining') }}:</span>
                <span class="font-bold">{{ number_format($offer) }}</span>
                <span style="color: var(--text-muted);">{{ \App\Services\Money::label($case['currency']) }}</span>
            </p>
            <p class="mt-1 text-xs" style="color: var(--text-muted);">
                {{ __('sanabel.donate_to.amount_prefilled') }}
            </p>
        @endif
    @else
        <h1 class="text-xl">{{ __('sanabel.public.general_donation') }}</h1>
        <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">
            {{ __('sanabel.public.general_donation_body') }}
        </p>
    @endif

    @if ($notice)
        <div class="card mt-5 text-center" x-data x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))">
            <p class="font-medium" style="color: var(--accent);">{{ $notice }}</p>

            @if ($thanks)
                <p class="mt-3 text-sm leading-loose">{{ __('sanabel.public.thanks_blessing') }}</p>
                <p class="mt-1 text-sm" style="color: var(--text-muted);">{{ __('sanabel.public.thanks_trust') }}</p>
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


            <a href="{{ route('cases.browse') }}" class="btn-secondary mt-5 inline-block no-underline">
                {{ __('sanabel.public.browse_cases') }}
            </a>
        </div>
    @endif

    @if ($error)
        <p class="mt-4 text-sm text-red-600 dark:text-red-400" x-data x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))">{{ $error }}</p>
    @endif

        <div class="card mt-5">
            {{-- No automatic transfers exist: a human moves the money, the
                 system records it (rule 7). --}}
            <form wire:submit="record" class="space-y-4">
                @if ($transferWallet)
                    <x-transfer-wallet :wallet="$transferWallet" />
                @else
                    <p class="text-sm" style="color: var(--text-muted);">{{ __('sanabel.transfer.none') }}</p>
                @endif

                {{-- T-434 — read before the transfer, not after. --}}
                <x-refund-policy />

                {{-- T-108 — asked of a guest only. A signed-in donor already
                     has a name and a number on file, and asking again would
                     be the sign-in this page exists to avoid. --}}
                @unless ($signedIn)
                    <div>
                        <label class="field-label" for="general-name">{{ __('sanabel.donation.donor') }}</label>
                        <input id="general-name" type="text" wire:model="name" class="field">
                        @error('name')
                            <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="field-label" for="general-phone">
                            {{ __('sanabel.donor.phone') }}
                            <span class="font-normal" style="color: var(--text-muted);">{{ __('sanabel.optional') }}</span>
                        </label>
                        {{-- T-339 — the code travels with the number. --}}
                        <x-phone-field
                            name="phone"
                            id="general-phone"
                            wire:model="phone"
                            class="field tabular w-full"
                            :help="__('sanabel.donation.phone_help')"
                        />
                        @error('phone')
                            <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                @endunless

                <div>
                    <label class="field-label" for="general-amount">{{ __('sanabel.donation.amount') }}</label>
                    <input id="general-amount" type="number" min="1" wire:model.live.debounce.400ms="amount" class="field tabular" dir="ltr">
                    @error('amount')
                        <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                {{-- T-498 — the fees and the share, and what is paid in all. --}}
                <x-donation-extras :extras="$extras" id="general-extras" :sham-cash="$shamCashOpen" />

                <div>
                    <label class="field-label" for="general-ref">{{ __('sanabel.donation.transaction_ref') }}</label>
                    <input id="general-ref" type="text" wire:model="transactionRef" class="field tabular" dir="ltr">
                    @error('transactionRef')
                        <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <x-ambassador-code-field id="general-ambassador-code" />

                {{-- T-123 — «لازم يتم رفع صورة الحوالة سواء pdf او أي صورة». --}}
                <div>
                    <label class="field-label" for="general-receipt">
                        {{ __('sanabel.donation.receipt_upload') }}
                    </label>

                    <input id="general-receipt" type="file" wire:model="receipt" class="field"
                           accept="image/*,application/pdf">

                    <p class="mt-1.5 text-xs" style="color: var(--text-muted);">
                        {{ __('sanabel.donation.receipt_help') }}
                    </p>

                    <p class="mt-1 text-xs" wire:loading wire:target="receipt">…</p>

                    @error('receipt')
                        <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-xl p-4 text-center leading-loose"
                     style="background: var(--page);">
                    <p class="font-medium">{{ __('sanabel.public.nudge_title') }}</p>
                    <p class="mt-1 text-sm" style="color: var(--text-muted);">{{ __('sanabel.public.nudge_hadith') }}</p>
                    <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.public.nudge_source') }}</p>
                </div>

                <button type="submit" class="btn-primary w-full justify-center">
                    <span wire:loading.remove wire:target="record">{{ __('sanabel.public.record_transfer') }}</span>
                    <span wire:loading wire:target="record">…</span>
                </button>

                {{-- T-386 — الدفع الآن عبر شام كاش. لا يظهر إلا لمن فُتح له:
                     البوابة مغلقة افتراضيًا وفوقها قائمة الحسابات. --}}
                @if ($shamCashOpen)
                    <button type="button" wire:click="payWithShamCash"
                            class="btn-secondary w-full justify-center">
                        <span wire:loading.remove wire:target="payWithShamCash">{{ __('sanabel.donation.shamcash_pay') }}</span>
                        <span wire:loading wire:target="payWithShamCash">…</span>
                    </button>

                    <p class="text-xs" style="color: var(--text-muted);">
                        {{ __('sanabel.donation.shamcash_hint') }}
                    </p>
                @endif
            </form>
        </div>

        @guest
            <p class="mt-4 text-center text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.donation.account_note') }}
                <a href="{{ route('login') }}" style="color: var(--accent);">{{ __('sanabel.public.login') }}</a>
            </p>
        @endguest

    <p class="mt-5 text-center text-sm">
        <a href="{{ route('cases.browse') }}" style="color: var(--accent);">
            {{ __('sanabel.public.general_donation_or_pick') }}
        </a>
    </p>
</div>
