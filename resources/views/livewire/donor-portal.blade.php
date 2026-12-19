<div class="space-y-6">
    {{-- T-335 — كل سبب رفض, مجموعاً في مكان يُرى. --}}
    <x-form-errors />
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl">{{ __('sanabel.public.my_donations') }}</h1>

        @if ($donor)
            <div class="flex items-center gap-2.5 text-sm">
                <span @class([
                    'badge gap-1.5',
                    'bg-gold-100 text-gold-800 dark:bg-gold-900/50 dark:text-gold-100' => $donor->badge === 'gold',
                    'bg-slate-200 text-slate-700 dark:bg-slate-700 dark:text-slate-100' => $donor->badge === 'silver',
                    'bg-brand-50 text-brand-700 dark:bg-brand-900/50 dark:text-brand-100' => $donor->badge === 'none',
                ])>
                    @if ($donor->badge !== 'none')
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="m12 2 2.9 6.1 6.6.9-4.8 4.6 1.2 6.6L12 17.1 6.1 20.2l1.2-6.6L2.5 9l6.6-.9L12 2Z"/>
                        </svg>
                    @endif
                    {{ __('sanabel.badge.' . $donor->badge) }}
                </span>
                <span style="color: var(--text-muted);">
                    {{ __('sanabel.public.verified_donations', ['count' => $donor->donations_count]) }}
                </span>
            </div>
        @endif
    </div>

    <div class="flex flex-wrap gap-3">
        <a href="{{ route('cases.browse') }}" class="btn-primary no-underline">{{ __('sanabel.public.cases') }}</a>
        <a href="{{ route('donor.basket') }}" class="btn-secondary no-underline">{{ __('sanabel.public.basket') }}</a>
        {{-- T-446 --}}
        <x-notices-link />
    </div>

    {{-- The second kind of donation: no file named, the association decides. --}}
    <div class="card space-y-4">
        <div>
            <h2 class="text-lg font-semibold">{{ __('sanabel.designation.general') }}</h2>
            <p class="mt-1 text-sm" style="color: var(--text-muted);">{{ __('sanabel.designation.general_help') }}</p>
        </div>

        {{-- T-394 — نفس البطاقة التي يراها الزائر على صفحة التبرع.

             كانت هذه الصفحة ترسم المحفظة بيدها: رقم بلا رمز QR, وبلا زر نسخ,
             وبلا رقم الحساب الذي يكتبه الناس باليد. فالمتبرع الذي أنشأ حسابا
             كان يرى أقل مما يراه زائر لم يسجل أصلا.

             والسبب أن هذه الكتلة كتبت قبل المكون, ثم أضيفت إلى المكون وحده
             ثلاث مرات (T-119 و T-123 و T-332) ولم تلحقها هذه. --}}
        @if ($generalRoute)
            <x-transfer-wallet :wallet="$generalRoute" />
        @else
            <p class="text-sm" style="color: var(--text-muted);">{{ __('sanabel.transfer.none') }}</p>
        @endif

        @if ($notice)
            <div class="alert-success" role="status" x-data x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))">{{ $notice }}</div>
        @endif
        @if ($error)
            <div class="alert-warning" role="alert" x-data x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))">{{ $error }}</div>
        @endif

        <form wire:submit="recordGeneral" class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="field-label" for="general-amount">{{ __('sanabel.public.amount') }}</label>
                <input id="general-amount" type="number" min="1" wire:model.live.debounce.400ms="generalAmount" class="field tabular" dir="ltr">
                @error('generalAmount')
                    <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label class="field-label" for="general-ref">{{ __('sanabel.donation.transaction_ref') }}</label>
                <input id="general-ref" type="text" wire:model="generalRef" class="field tabular" dir="ltr">
                @error('generalRef')
                    <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>

            <x-ambassador-code-field id="portal-ambassador-code" />

            {{-- T-498 — the fees and the share, and what is paid in all. --}}
            @if ($extras['fee_offered'] || $extras['sustain_offered'])
                <div class="sm:col-span-2">
                    <x-donation-extras :extras="$extras" id="portal-extras" />
                </div>
            @endif

            <div class="sm:col-span-2">
                <button type="submit" class="btn-primary">
                    <span wire:loading.remove wire:target="recordGeneral">{{ __('sanabel.public.record_transfer') }}</span>
                    <span wire:loading wire:target="recordGeneral">…</span>
                </button>
            </div>
        </form>
    </div>

    @if ($donations->isEmpty())
        <x-empty-state :title="__('sanabel.public.no_donations')" :body="__('sanabel.public.no_donations_help')">
            <a href="{{ route('cases.browse') }}" class="btn-primary mt-2 no-underline">
                {{ __('sanabel.public.browse_cases') }}
            </a>
        </x-empty-state>
    @else
        <div class="card overflow-x-auto !p-0">
            <table class="w-full text-sm">
                <thead style="background-color: var(--page); color: var(--text-muted);">
                    <tr>
                        {{-- T-203 — the platform's own number first, because it is
                             the one the association can quote back. --}}
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.donation.reference_no') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.donation.transaction_ref') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.donation.amount') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.designation.label') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.beneficiary.status') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.public.covered_files') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.donation.received_at') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.donation.receipt') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('sanabel.donation.transfer_record_seen') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y" style="border-color: var(--border);">
                    @foreach ($donations as $donation)
                        <tr>
                            {{-- T-262 — the platform's own number opens the
                                 receipt that prints it. No tenth column for a
                                 link whose label would be the number already
                                 in this cell. --}}
                            <td class="tabular px-4 py-3 text-xs font-medium" dir="ltr">
                                @if ($donation['issued_receipt'])
                                    <a href="{{ $donation['issued_receipt'] }}" target="_blank" rel="noopener"
                                       title="{{ __('sanabel.donation_receipt.open') }}"
                                       style="color: var(--brand-primary);">{{ $donation['reference_no'] }}</a>
                                @else
                                    {{ $donation['reference_no'] }}
                                @endif
                            </td>
                            <td class="tabular px-4 py-3 text-xs" dir="ltr">{{ $donation['transaction_ref'] }}</td>
                            <td class="tabular px-4 py-3 font-medium">{{ number_format($donation['amount']) }}</td>
                            <td class="px-4 py-3 text-xs" style="color: var(--text-muted);">{{ $donation['designation_label'] }}</td>
                            <td class="px-4 py-3">
                                <span @class([
                                    'badge',
                                    'bg-brand-50 text-brand-700 dark:bg-brand-900/50 dark:text-brand-100' => $donation['status'] === 'verified',
                                    'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200' => $donation['status'] === 'rejected',
                                    'bg-gold-100 text-gold-800 dark:bg-gold-900/50 dark:text-gold-100' => $donation['status'] === 'pending',
                                    'bg-slate-200 text-slate-700 dark:bg-slate-700 dark:text-slate-100' => $donation['status'] === 'reversed',
                                ])>{{ $donation['status_label'] }}</span>

                                {{-- T-181 — a refusal says what was wrong with
                                     it. «مرفوضة» on its own leaves the donor
                                     guessing whether to send the money again
                                     or to photograph the slip again. --}}
                                {{-- T-485 — the ambassador's tag on a transfer still
                                     waiting, which the donor may take off. --}}
                                @if ($donation['attributed'] && $donation['status'] === 'pending')
                                    <p class="mt-1.5 text-xs" style="color: var(--text-muted);">
                                        {{ __('sanabel.ambassador_points.attributed') }} ·
                                        <button type="button" class="underline" wire:click="removeAttribution({{ $donation['id'] }})">
                                            {{ __('sanabel.ambassador_points.remove_attribution') }}
                                        </button>
                                    </p>
                                @endif

                                @if ($donation['reject_reason'])
                                    <p class="mt-1.5 max-w-xs text-xs leading-relaxed" style="color: var(--text-muted);">
                                        {{ $donation['reject_reason'] }}
                                    </p>
                                @endif
                            </td>
                            {{-- File numbers only. Nothing that identifies a family. --}}
                            <td class="tabular px-4 py-3 text-xs" style="color: var(--text-muted);">
                                {{ $donation['cases']->join('، ') ?: '—' }}
                            </td>
                            <td class="tabular px-4 py-3" style="color: var(--text-muted);">{{ $donation['created_at'] }}</td>
                            {{-- T-181 — the donor's own slip, so they can see
                                 what the treasurer was reading. --}}
                            <td class="px-4 py-3 text-xs">
                                @if ($donation['receipt'])
                                    <a href="{{ $donation['receipt'] }}" target="_blank" rel="noopener"
                                       class="font-medium" style="color: var(--brand-primary);">
                                        {{ __('sanabel.donation.receipt_open') }}
                                    </a>
                                @else
                                    <span style="color: var(--text-muted);">{{ __('sanabel.donation.receipt_none') }}</span>
                                @endif
                            </td>

                            {{-- Proof the association moved the money onward. --}}
                            <td class="px-4 py-3 text-xs">
                                @if ($donation['transfer_record'])
                                    <a href="{{ $donation['transfer_record'] }}" target="_blank" rel="noopener"
                                       class="font-medium" style="color: var(--brand-primary);">
                                        {{ __('sanabel.public.more') }}
                                    </a>
                                @else
                                    <span style="color: var(--text-muted);">{{ __('sanabel.donation.transfer_record_none') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{--
        T-268 — the cards this donor gave, and the button that sends one on.

        Only issued cards: one still waiting on the finance desk has no page
        to open yet, and offering to send it would promise what the link
        cannot keep.

        The recipient's name and the WhatsApp link both appear here and
        nowhere else — this is the giver's own page, behind their own
        account. The card's public page carries neither, on purpose.
    --}}
    @if ($gifts->isNotEmpty())
        <h2 class="mt-10 text-lg font-bold">{{ __('sanabel.gift.my_cards') }}</h2>

        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            @foreach ($gifts as $gift)
                <div class="card">
                    <p class="tabular text-xs" dir="ltr" style="color: var(--text-muted);">
                        {{ $gift['reference_no'] }}
                    </p>

                    <p class="mt-1 font-medium">
                        {{ __('sanabel.gift.to_recipient', ['recipient' => $gift['recipient']]) }}
                    </p>

                    <p class="tabular mt-1 text-sm" style="color: var(--text-muted);">
                        {{ number_format($gift['amount']) }} {{ \App\Services\Money::short() }}
                        @if ($gift['issued_at'])
                            · {{ $gift['issued_at'] }}
                        @endif
                    </p>

                    <div class="mt-3 flex flex-wrap gap-2">
                        <a href="{{ $gift['card'] }}" target="_blank" rel="noopener"
                           class="btn-secondary no-underline">{{ __('sanabel.gift.open_card') }}</a>

                        <a href="{{ $gift['share'] }}" target="_blank" rel="noopener"
                           class="btn-primary no-underline">{{ __('sanabel.gift.send_whatsapp') }}</a>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <x-my-complaints :complaints="$complaints" />
</div>
