@php($title = __('sanabel.ambassador.my_page'))
<div class="mx-auto max-w-2xl">
    <h1 class="text-2xl">{{ __('sanabel.ambassador.my_page') }}</h1>

    <p class="mt-2 text-sm" style="color: var(--text-muted);">
        {{ __('sanabel.ambassador.my_page_lead') }}
    </p>

    {{-- The link, and the same link as a square somebody photographs. --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador.code') }}</h2>

        <div class="mt-3 flex flex-col items-center gap-4 sm:flex-row">
            <div class="w-32 shrink-0 [&>svg]:h-auto [&>svg]:w-full">{!! $qrSvg !!}</div>

            <div class="min-w-0 flex-1">
                <p class="break-all rounded-xl p-3 text-sm" dir="ltr"
                   style="background: var(--page); color: var(--text);">{{ $link }}</p>

                <p class="mt-2 text-xs" style="color: var(--text-muted);">
                    {{ __('sanabel.ambassador.code_help') }}
                </p>
            </div>
        </div>
    </section>

    {{-- T-365 — counts, never points, and never a payment.

         «لا تفاصيل دفع فردية للسفير اطلاقا». An ambassador is told how many
         people gave through their link; who they are and what each gave are
         not theirs, and small numbers are withheld rather than shown exactly
         because «two donors gave» is a sentence about what one of them gave. --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador.what_it_brought') }}</h2>

        @if (! $anyYet)
            <p class="mt-3 text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.ambassador.none_yet') }}
            </p>
        @elseif ($donors === null && $donations === null)
            <p class="mt-3 text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.ambassador.too_few', ['count' => $fewest]) }}
            </p>
        @else
            <div class="mt-3 grid grid-cols-2 gap-4">
                <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                    <p class="tabular text-2xl">{{ $donors ?? '—' }}</p>
                    <p class="mt-1 text-xs" style="color: var(--text-muted);">
                        {{ __('sanabel.ambassador.donors_brought') }}
                    </p>
                </div>

                <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                    <p class="tabular text-2xl">{{ $donations ?? '—' }}</p>
                    <p class="mt-1 text-xs" style="color: var(--text-muted);">
                        {{ __('sanabel.ambassador.donations_brought') }}
                    </p>
                </div>
            </div>
        @endif

        <p class="mt-4 text-xs" style="color: var(--text-muted);">
            {{ __('sanabel.ambassador.no_payment_details') }}
        </p>
    </section>

    {{-- The account's own state, said plainly rather than left to be guessed
         from a page that quietly shows nothing. --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador.status') }}</h2>

        <p class="mt-2 text-sm">{{ __('sanabel.ambassador.status_'.$ambassador->status) }}</p>

        @if ($ambassador->status === \App\Models\Ambassador::SUSPENDED && $ambassador->suspend_reason_ar)
            <p class="mt-2 text-sm" style="color: var(--text-muted);">
                {{ $ambassador->suspend_reason_ar }}
            </p>
        @endif
    </section>
</div>
