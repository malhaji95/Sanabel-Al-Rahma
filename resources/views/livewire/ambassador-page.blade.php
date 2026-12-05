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


    {{-- T-373 — «المكتبة الاعلامية»: the shelf, and the words that come off it.

         The association writes the post once and every ambassador shares the
         same words. Each item carries its picture, the sentence to copy, and
         where the post points — and the line under it says the thing an
         ambassador has to know: the credit follows their own link, not the
         post's destination. --}}
    @if ($kit->isNotEmpty())
        <section class="card mt-6">
            <h2 class="text-base">{{ __('sanabel.media_kit.plural') }}</h2>

            <p class="mt-1 text-xs" style="color: var(--text-muted);">
                {{ __('sanabel.media_kit.lead') }}
            </p>

            <div class="mt-4 space-y-5">
                @foreach ($kit as $item)
                    <article class="rounded-xl border p-3" style="border-color: var(--border);">
                        @if ($item->imageUrl())
                            <img src="{{ $item->imageUrl() }}" alt="{{ $item->title_ar }}"
                                 class="mb-3 w-full rounded-lg object-cover"
                                 loading="lazy" decoding="async">
                        @endif

                        <h3 class="text-sm font-semibold">{{ $item->title_ar }}</h3>

                        @if (filled($item->body_ar))
                            {{-- Copied whole, line breaks and all: the breaks
                                 the association typed are part of the post. --}}
                            <div x-data="{ copied: false }" class="mt-2">
                                <p x-ref="post"
                                   class="whitespace-pre-line rounded-lg p-3 text-sm leading-relaxed"
                                   style="background: var(--page);">{{ $item->body_ar }}</p>

                                <button type="button" class="btn-secondary mt-2 text-xs"
                                        @click="navigator.clipboard
                                            ?.writeText($refs.post.textContent)
                                            .then(() => { copied = true; setTimeout(() => copied = false, 2000) })
                                            .catch(() => {})">
                                    <span x-show="! copied">{{ __('sanabel.media_kit.copy') }}</span>
                                    <span x-show="copied" x-cloak>{{ __('sanabel.media_kit.copied') }}</span>
                                </button>
                            </div>
                        @endif

                        @if (filled($item->link))
                            <p class="mt-2 break-all text-xs" dir="ltr">
                                <a href="{{ $item->link }}" target="_blank" rel="noopener"
                                   style="color: var(--accent);">{{ $item->link }}</a>
                            </p>
                        @endif

                        @if ($item->imageUrl())
                            <a href="{{ $item->imageUrl() }}" download
                               class="mt-2 inline-block text-xs underline" style="color: var(--accent);">
                                {{ __('sanabel.media_kit.save_image') }}
                            </a>
                        @endif
                    </article>
                @endforeach
            </div>

            {{-- The one thing an ambassador has to know about sharing any of
                 this, said once under the shelf rather than on every item. --}}
            <p class="mt-4 text-xs" style="color: var(--text-muted);">
                {{ __('sanabel.media_kit.share_your_own_link') }}
            </p>
        </section>
    @endif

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
