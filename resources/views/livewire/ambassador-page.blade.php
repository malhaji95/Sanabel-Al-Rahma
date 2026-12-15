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

    {{-- T-486 — interface أ: the tiles, in the order V4.1 draws them.

         «لا تفاصيل دفع فردية للسفير»: counts and totals only, and both are
         withheld until three different donors stand behind them, because
         «two donors gave» is a sentence about what one of them gave. --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador.what_it_brought') }}</h2>

        @if ($notice)
            <div class="alert-success mt-3" role="status">{{ $notice }}</div>
        @endif

        <div class="mt-3 grid grid-cols-2 gap-3">
            <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                <p class="tabular text-2xl">{{ $donors ?? '—' }}</p>
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.unique_donors') }}</p>
            </div>
            <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                <p class="tabular text-2xl">{{ $giving === null ? '—' : number_format($giving) }}</p>
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.confirmed_giving') }}</p>
            </div>
            <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                <p class="tabular text-2xl">{{ number_format($summary['sunbulas']) }}</p>
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.sunbulas') }}</p>
            </div>
            <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                <p class="tabular text-2xl">{{ number_format($summary['approved']) }}</p>
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.confirmed_points') }}</p>
            </div>
            <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                <p class="text-base">{{ $summary['level'] ? __('sanabel.ambassador_points.levels.'.$summary['level']) : __('sanabel.ambassador_points.no_level') }}</p>
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.current_level') }}</p>
            </div>
            <div class="rounded-xl p-4 text-center" style="background: var(--page);">
                <p class="text-sm">
                    @if ($summary['next_level'])
                        {{ __('sanabel.ambassador_points.goal_remaining', ['level' => __('sanabel.ambassador_points.levels.'.$summary['next_level']), 'points' => number_format($summary['remaining'])]) }}
                    @else
                        {{ __('sanabel.ambassador_points.goal_reached') }}
                    @endif
                </p>
                <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.goal') }}</p>
            </div>
        </div>

        @if ($anyYet && $donors === null)
            <p class="mt-3 text-xs" style="color: var(--text-muted);">
                {{ __('sanabel.ambassador.too_few', ['count' => $fewest]) }}
            </p>
        @elseif (! $anyYet)
            <p class="mt-3 text-sm" style="color: var(--text-muted);">{{ __('sanabel.ambassador.none_yet') }}</p>
        @endif

        {{-- Answer (2): pending, approved and cancelled, apart. --}}
        <div class="mt-4 grid grid-cols-3 gap-3 text-center text-sm">
            <div class="rounded-xl p-3" style="background: var(--page);">
                <p class="tabular text-lg">{{ number_format($summary['pending']) }}</p>
                <p class="text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.pending') }}</p>
            </div>
            <div class="rounded-xl p-3" style="background: var(--page);">
                <p class="tabular text-lg">{{ number_format($summary['approved']) }}</p>
                <p class="text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.approved') }}</p>
            </div>
            <div class="rounded-xl p-3" style="background: var(--page);">
                <p class="tabular text-lg">{{ number_format($summary['cancelled']) }}</p>
                <p class="text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.cancelled') }}</p>
            </div>
        </div>

        <p class="mt-3 text-xs" style="color: var(--text-muted);">
            {{ __('sanabel.ambassador_points.states_help') }}
            {{ __('sanabel.ambassador_points.sunbula_help', ['points' => $sunbulaPoints]) }}
            {{ __('sanabel.ambassador_points.not_money') }}
        </p>

        @if ($campaigns->isNotEmpty())
            <h3 class="mt-5 text-sm font-semibold">{{ __('sanabel.ambassador_points.by_campaign') }}</h3>
            <ul class="mt-2 space-y-1 text-sm">
                @foreach ($campaigns as $campaign)
                    <li class="flex justify-between gap-3">
                        <span>{{ $campaign['title'] }}</span>
                        <span class="tabular">{{ number_format($campaign['total']) }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.by_campaign_help', ['count' => $fewest]) }}</p>
        @endif

        <p class="mt-4 text-xs" style="color: var(--text-muted);">
            {{ __('sanabel.ambassador.no_payment_details') }}
        </p>
    </section>

    {{-- «شارك الخير — زر رئيسي». --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador_points.share') }}</h2>
        <div class="mt-3">
            <x-share-button :url="$link" :title="__('sanabel.app_name')" />
        </div>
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

    {{-- «سجل النقاط • ملخص شهري» — by the period the points are for and by source, never by donor. --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador_points.monthly') }}</h2>
        <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.period_help') }}</p>
        @if ($financialWithheld)
            <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.financial_withheld', ['count' => $fewest]) }}</p>
        @endif

        @if ($monthly->isEmpty())
            @unless ($financialWithheld)
                <p class="mt-3 text-sm" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.no_points_yet') }}</p>
            @endunless
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-xs" style="color: var(--text-muted);">
                            <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.period') }}</th>
                            <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.pending') }}</th>
                            <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.approved') }}</th>
                            <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.cancelled') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($monthly as $row)
                            <tr class="border-t" style="border-color: var(--border);">
                                <td class="tabular py-2" dir="ltr">{{ $row['month'] }}</td>
                                <td class="tabular py-2">{{ number_format($row['pending']) }}</td>
                                <td class="tabular py-2">{{ number_format($row['approved']) }}</td>
                                <td class="tabular py-2">{{ number_format($row['cancelled']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <details class="mt-4">
                <summary class="cursor-pointer text-sm font-semibold">{{ __('sanabel.ambassador_points.log') }}</summary>
                <div class="mt-2 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-xs" style="color: var(--text-muted);">
                                <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.period') }}</th>
                                <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.source') }}</th>
                                <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.pending') }}</th>
                                <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.approved') }}</th>
                                <th class="py-2 text-start font-medium">{{ __('sanabel.ambassador_points.cancelled') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($log as $row)
                                <tr class="border-t" style="border-color: var(--border);">
                                    <td class="tabular py-2" dir="ltr">{{ $row['month'] }}</td>
                                    <td class="py-2">{{ __('sanabel.ambassador_points.sources.'.$row['source']) }}</td>
                                    <td class="tabular py-2">{{ number_format($row['pending']) }}</td>
                                    <td class="tabular py-2">{{ number_format($row['approved']) }}</td>
                                    <td class="tabular py-2">{{ number_format($row['cancelled']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif
    </section>

    {{-- «الدعم والاعتراضات» — §14: thirty days, ten working days. --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador_points.support') }}</h2>
        <p class="mt-1 text-xs" style="color: var(--text-muted);">
            {{ __('sanabel.ambassador_points.objection_help', ['days' => $objectionDays, 'working' => $workingDays]) }}
        </p>

        <form wire:submit="object" class="mt-3 space-y-3">
            <div>
                <label class="field-label" for="objection-month">{{ __('sanabel.ambassador_points.objection_month') }}</label>
                <select id="objection-month" wire:model="objectionMonth" class="field">
                    <option value="">—</option>
                    @foreach ($months as $month)
                        <option value="{{ $month }}">{{ $month }}</option>
                    @endforeach
                </select>
                @error('objectionMonth')
                    <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>
            <div>
                <label class="field-label" for="objection-body">{{ __('sanabel.ambassador_points.objection_body') }}</label>
                <textarea id="objection-body" wire:model="objectionBody" rows="3" class="field"></textarea>
                @error('objectionBody')
                    <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>
            <button type="submit" class="btn-secondary">{{ __('sanabel.ambassador_points.objection_send') }}</button>
        </form>

        <h3 class="mt-5 text-sm font-semibold">{{ __('sanabel.ambassador_points.my_objections') }}</h3>
        @forelse ($objections as $objection)
            <p class="mt-2 text-sm">
                <span class="tabular" dir="ltr">{{ $objection->reference_no }}</span> ·
                {{ $objection->subject_ar }} ·
                {{ __('sanabel.complaint_status.'.$objection->status) }}
            </p>
        @empty
            <p class="mt-2 text-sm" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.no_objections') }}</p>
        @endforelse
    </section>

    {{-- §12 «النشر بموافقة منفصلة». --}}
    <section class="card mt-6">
        <h2 class="text-base">{{ __('sanabel.ambassador_points.recognition') }}</h2>
        <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.recognition_help') }}</p>
        @if ($ambassador->recognition_consent_at)
            <p class="mt-2 text-sm">{{ __('sanabel.ambassador_points.recognition_given', ['date' => $ambassador->recognition_consent_at->translatedFormat('Y-m-d')]) }}</p>
        @endif
        <button type="button" wire:click="toggleRecognition" class="btn-secondary mt-3 text-xs">
            {{ $ambassador->recognition_consent_at ? __('sanabel.ambassador_points.recognition_off') : __('sanabel.ambassador_points.recognition_on') }}
        </button>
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
