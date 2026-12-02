{{--
    T-123 — «خيار عرض QR Code الخاص بمحفظة سنابل لدى شام كاش لسهولة عملية
    التبرع», 26 October.

    One destination for every transfer, and now a code to photograph instead
    of a number to copy by hand. The code carries the wallet number and
    nothing else: a donor scans it into their own wallet app, and no name
    and no amount travels with it.

    Drawn by the application itself (T-119), so the number is never handed to
    a code-generating service on the open internet.

    T-332 — and a button that copies, because a donor at a counter has no
    code to photograph and no patience for thirty-two characters typed by
    hand. Both identifiers carry one: the long one the wallet app reads, and
    the sixteen-digit account number a person types into a transfer.

    The copy is best-effort. `navigator.clipboard` is refused on an insecure
    origin and in some in-app browsers, so the numbers stay `select-all` and
    the button simply does nothing visible when it cannot write — never an
    error on a page where somebody is about to send money.
--}}
@props(['wallet'])

@php($qr = $wallet ? app(App\Services\QrCode::class)->svg($wallet['wallet'], moduleSize: 4) : null)

<div class="space-y-3">
    <p class="text-sm font-medium">{{ __('sanabel.transfer.single') }}</p>

    <div class="rounded-lg border p-4" style="border-color: var(--border);">
        <p class="text-sm font-semibold" style="color: var(--brand-primary);">
            {{ __('sanabel.transfer.destination') }}
        </p>

        <div class="mt-2 flex flex-wrap items-center gap-2" x-data="{ copied: false }">
            <p class="tabular select-all break-all text-lg font-bold" dir="ltr">{{ $wallet['wallet'] }}</p>

            <button
                type="button"
                class="btn-secondary shrink-0 !px-3 !py-1 text-xs"
                @click="navigator.clipboard?.writeText(@js($wallet['wallet']))
                    .then(() => { copied = true; setTimeout(() => copied = false, 2000) })
                    .catch(() => {})"
            >
                <span x-show="! copied">{{ __('sanabel.transfer.copy') }}</span>
                <span x-show="copied" x-cloak>{{ __('sanabel.transfer.copied') }}</span>
            </button>
        </div>

        <p class="mt-1 text-xs" style="color: var(--text-muted);">
            {{ __('sanabel.transfer.holder') }}: {{ $wallet['holder'] }}
        </p>

        {{-- The number a person types by hand, when the association has one. --}}
        @if (! empty($wallet['account']))
            <div class="mt-4 border-t pt-3" style="border-color: var(--border);">
                <p class="text-xs" style="color: var(--text-muted);">
                    {{ __('sanabel.transfer.account') }}
                </p>

                <div class="mt-1 flex flex-wrap items-center gap-2" x-data="{ copied: false }">
                    <p class="tabular select-all break-all text-lg font-bold" dir="ltr">{{ $wallet['account'] }}</p>

                    <button
                        type="button"
                        class="btn-secondary shrink-0 !px-3 !py-1 text-xs"
                        @click="navigator.clipboard?.writeText(@js($wallet['account']))
                            .then(() => { copied = true; setTimeout(() => copied = false, 2000) })
                            .catch(() => {})"
                    >
                        <span x-show="! copied">{{ __('sanabel.transfer.copy') }}</span>
                        <span x-show="copied" x-cloak>{{ __('sanabel.transfer.copied') }}</span>
                    </button>
                </div>
            </div>
        @endif

        @if ($qr)
            <figure class="mt-4 flex flex-col items-center gap-2">
                {{-- White behind it on both schemes: a scanner reads dark on light. --}}
                <div class="rounded-xl bg-white p-2" role="img"
                     aria-label="{{ __('sanabel.transfer.qr_alt') }}">
                    {!! $qr !!}
                </div>

                <figcaption class="text-xs" style="color: var(--text-muted);">
                    {{ __('sanabel.transfer.qr_help') }}
                </figcaption>
            </figure>
        @endif
    </div>
</div>
