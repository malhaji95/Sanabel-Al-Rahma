{{--
    T-83 — `monthly` is the family's own monthly funding, resolved by the
    controller through MaskedCaseResource and nothing else, and null when the
    campaign belongs to no family or when the association has closed the
    switch. Rule 2 admits no second route to a donor's screen, and a campaign
    page is a donor's screen.
--}}
{{--
    T-117 — `full` is the campaign on its own page rather than in the list:
    the same card, with the three-line clamp off and the title no longer a
    link to where the reader already is. One component for both, so a figure
    on the page can never disagree with the figure on the list.
--}}
{{--
    T-327 — `compact` is the card as their approved front page draws it: the
    picture, the name, a line or two, and the link to the campaign's own page.
    No meter, no funding figures, no buttons.

    Their reason is sound and worth keeping. On a telephone the full card runs
    to most of a screen each, so four campaigns became a scroll nobody reaches
    the end of — ours stood at eleven thousand pixels against their seven. All
    of the card is one click away, on the page built to carry it.
--}}
@props(['campaign', 'monthly' => null, 'full' => false, 'compact' => false])

@php
    $collected = $campaign->collectedAmount();
    $progress = $campaign->progressPercent($collected);
    // T-103 — never below zero: a campaign that overshoots its goal has
    // nothing remaining, not a negative amount outstanding.
    $outstanding = max(0, $campaign->goal_amount - $collected);
@endphp

<article id="campaign-{{ $campaign->id }}" @class([
    'flex h-full flex-col scroll-mt-24',
    'card-interactive' => ! $full,
    'card' => $full,
    'overflow-hidden' => $compact,
])>
    {{-- T-123 — «عند إضافة حملة نحتاج أن يكون متوفر خيار رفع صورة». --}}
    {{-- T-463 — «الصورة تظهر مقصوصة سواء بالصفحة الرئيسية أو داخل تفاصيل
         الفزعة», 15 December. Their pictures are 1200×500 banners with words
         on them, and a fixed 160px height cut the words off at the sides of
         every card. The frame is now 12:5 on every screen, so their size
         fills it exactly, and anything else is shown whole on the page colour
         rather than cut or stretched. --}}
    {{-- T-467 — on the front page the banner runs to the card's edges, as the
         doors' pictures below it do, so none of its width goes to padding.
         The margins undo the card's own p-5; the article's overflow-hidden
         rounds its top corners. The list and the campaign's page keep the
         framed picture. --}}
    @if ($campaign->imageUrl())
        <img src="{{ $campaign->imageUrl() }}"
             alt="{{ $campaign->title_ar }}"
             width="1200" height="500"
             @class([
                 'mb-3 aspect-[12/5] object-contain',
                 '-mx-5 -mt-5 w-[calc(100%_+_2.5rem)] max-w-none' => $compact,
                 'w-full rounded-xl' => ! $compact,
             ])
             style="background-color: var(--page);"
             loading="lazy" decoding="async">
    @endif

    @if ($full)
        <h2 class="text-2xl leading-snug">{{ $campaign->title_ar }}</h2>
    @else
        <h3 class="text-base">
            <a href="{{ route('campaign.public', $campaign) }}" class="no-underline hover:underline">
                {{ $campaign->title_ar }}
            </a>
        </h3>
    @endif

    {{--
        T-406 — «نحتاج رقم الملف يظهر بالصفحة الرئيسي ورقم الملف ليس الحالات»,
        12 December.

        Every فزعة has minted its own number on creation since T-263, and the
        money given to it is booked against that number. It was simply never
        drawn anywhere a donor could read it back — so a donor who gave to one
        and wanted to ask about it had the association's word for which one it
        was and nothing else. Drawn on all three variants, the front page
        included, because the front page is where they asked for it.
    --}}
    @if ($campaign->reference_no)
        <p class="mt-1 text-xs" style="color: var(--text-muted);">
            {{ __('sanabel.campaign.reference_no') }}:
            <span class="tabular font-semibold" dir="ltr">{{ $campaign->reference_no }}</span>
        </p>
    @endif

    @if ($campaign->body_ar)
        <p @class([
            'mt-2 text-sm leading-relaxed',
            'line-clamp-2' => $compact,
            'line-clamp-3' => ! $full && ! $compact,
            // The association types the story in a box; the line breaks they
            // put in it are part of what they wrote.
            'whitespace-pre-line leading-loose' => $full,
        ]) style="color: var(--text-muted);">
            {{ $campaign->body_ar }}
        </p>

        @unless ($full)
            <a href="{{ route('campaign.public', $campaign) }}"
               class="mt-1.5 text-sm" style="color: var(--accent);">
                {{ __('sanabel.public.open_campaign') }}
            </a>
        @endunless
    @endif

    @unless ($compact)

    {{--
        T-103 — the project, fenced off from the family's monthly funding
        below it. The association read a card on 15 October that said a
        project stood at 40% and that the month was fully covered, and read
        the two as a contradiction. They are two different asks on one page,
        so each now says which one it is.
    --}}
    <div class="mt-5 rounded-xl border p-3" style="border-color: var(--border);">
        <p class="mb-2 text-xs font-semibold" style="color: var(--text-muted);">
            {{ __('sanabel.public.project_block') }}
        </p>

        <div class="flex items-baseline justify-between text-sm">
            <span style="color: var(--text-muted);">{{ __('sanabel.public.progress') }}</span>
            <span class="tabular font-semibold">{{ $progress }}%</span>
        </div>

        <div
            class="meter mt-1.5"
            role="progressbar"
            aria-valuenow="{{ $progress }}"
            aria-valuemin="0"
            aria-valuemax="100"
            aria-label="{{ __('sanabel.public.progress') }}"
        >
            @if ($progress > 0)
                <div class="meter-fill meter-fill-{{ $campaign->progressBand($progress) }}"
                     style="width: {{ $progress }}%"></div>
            @endif
        </div>

        {{--
            T-103 — three named figures instead of «24,000 / SYP 60,000».
            A slash between two numbers has no direction in a page that runs
            right to left, and the association said plainly that a donor
            cannot tell which of the two is which.
        --}}
        <dl class="mt-3 grid grid-cols-3 gap-2 text-center text-sm">
            @foreach ([
                [__('sanabel.public.goal'), $campaign->goal_amount, 'var(--text-muted)'],
                [__('sanabel.public.collected'), $collected, 'var(--accent)'],
                [__('sanabel.public.remaining'), $outstanding, 'var(--text)'],
            ] as [$label, $figure, $colour])
                <div class="rounded-lg p-2" style="background-color: var(--page);">
                    <dt class="text-xs" style="color: var(--text-muted);">{{ $label }}</dt>
                    <dd class="tabular mt-0.5 font-bold" style="color: {{ $colour }};">{{ number_format($figure) }}</dd>
                </div>
            @endforeach
        </dl>

        <p class="mt-1.5 text-center text-xs" style="color: var(--text-muted);">{{ \App\Services\Money::label($campaign->currency) }}</p>
    </div>

    @if ($monthly)
        <div class="mt-3 rounded-xl border p-3 text-sm" style="border-color: var(--border); background-color: var(--page);">
            <p class="font-medium">{{ __('sanabel.funding.show_monthly_funding_on_campaign') }}</p>

            @unless ($monthly['is_covered'])
                <p class="mt-1 text-xs" style="color: var(--text-muted);">
                    {{ __('sanabel.funding.covers_month', ['month' => $monthly['coverage_month_label']]) }}
                </p>
            @endunless

            <p class="mt-1.5">
                @if ($monthly['is_covered'])
                    <span class="font-bold">
                        {{ __('sanabel.funding.month_complete', ['month' => $monthly['coverage_month_label']]) }}
                    </span>
                @else
                    <span style="color: var(--text-muted);">{{ __('sanabel.public.remaining') }}:</span>
                    <span class="tabular font-bold">{{ number_format($monthly['remaining_amount']) }}</span>
                    <span style="color: var(--text-muted);">
                        {{ __('sanabel.public.of_total', ['total' => number_format($monthly['need_amount'])]) }}
                        {{ \App\Services\Money::label($monthly['currency']) }}
                    </span>
                @endif
            </p>

            {{--
                T-103 — the link says where the money goes, which was the
                association's second note of 15 October. This block reports
                one month, deliberately: the turn of the month belongs to the
                family's own page. So when the month is answered the link
                says that is where the next one is funded, rather than
                reading «تبرع الآن» under the words «اكتملت التغطية».
            --}}
            @if ($monthly['is_covered'])
                <p class="mt-1 text-xs" style="color: var(--text-muted);">
                    {{ __('sanabel.public.next_month_on_file') }}
                </p>
            @endif

            <a href="{{ route('opportunity', $monthly['file_number']) }}"
               class="mt-2 inline-block text-xs underline" style="color: var(--accent);">
                @if ($monthly['is_covered'])
                    {{ __('sanabel.public.open_family_file') }}
                @else
                    {{ __('sanabel.public.donate_for_month', ['month' => $monthly['coverage_month_label']]) }}
                @endif
            </a>
        </div>
    @endif

    {{-- Shown to the donor before payment (docs/03-rules.md §7). --}}
    <details class="mt-4 text-sm">
        <summary class="cursor-pointer font-medium" style="color: var(--accent);">
            {{ __('sanabel.campaign.surplus_policy') }}
        </summary>
        <p class="mt-2 leading-relaxed" style="color: var(--text-muted);">
            {{ $campaign->surplus_policy_text_ar }}
        </p>
        {{-- T-434 — and the platform's own, beside it. --}}
        <x-refund-policy class="mt-3" />
    </details>

    {{--
        T-123 — «هل المفروض تظهر كلمة التبرع لدى كل حملة؟ أم انها تظهر فقط
        لمستخدمين برتبة متبرع؟», 26 October.

        It used to appear for a signed-in donor and for nobody else, so a
        visitor reading a campaign — which is who a campaign is written for —
        was shown a goal, a bar, and no way to give to it. The form still
        belongs to an account, because a pledge holds money against the goal
        and has to be somebody's; what a visitor gets is the way in.
    --}}
    @if ($campaign->acceptsPledges($collected) && auth()->user()?->givesAsThemselves())
        <livewire:pledge-to-campaign :campaign="$campaign" :key="'pledge-' . $campaign->id" />
    @elseif (auth()->user()?->isFamily())
        {{-- T-399 — ولا شيء. «حساب عيلة وبدها تتبرع؟ هاد الخيار مرفوض وغير
             ممكن» (T-220), وصفحةُ الحالةِ تفعلُ هذا منذُ يومِها. وهذه كانتْ
             ترسمُ للأسرةِ زرَّ «تبرع الآن» وسطراً يقولُ إنّ تبرعَها يُتابَع. --}}
    @elseif ($campaign->acceptsPledges($collected))
        <div class="mt-auto space-y-2 pt-4">
            @feature('general_donation')
            {{-- T-367 — the campaign goes with them. Without it the transfer
                 landed in the general fund and this bar stayed at zero. --}}
            <a href="{{ route('donate.general', ['campaign' => $campaign->id]) }}"
               class="btn-primary block text-center no-underline">
                {{ __('sanabel.public.donate_now') }}
            </a>
            @endfeature

            {{-- T-369 ثمَّ T-399 — ولم يبقَ هنا إلّا الزائر.

                 كانَ هذا الفرعُ يستقبلُ الزائرَ وحسابَ الموظّفِ معاً, فبُنِيَ
                 له سطرانِ يختارُ بينَهما. والموظّفُ صارَ يرى الصندوقَ نفسَه
                 فوق, والأسرةُ رُدَّتْ قبلَه — فمن يصلُ إلى هنا لا حسابَ له,
                 وجملةٌ واحدةٌ تكفيه. --}}
            <p class="text-center text-xs" style="color: var(--text-muted);">
                <a href="{{ route('login') }}" style="color: var(--accent);">
                    {{ __('sanabel.public.login') }}
                </a>
                {{ __('sanabel.public.pledge_needs_account') }}
            </p>
        </div>
    @else
        <p class="mt-auto pt-4 text-sm" style="color: var(--text-muted);">
            {{ __('sanabel.public.campaign_closed') }}
        </p>
    @endif

    <div class="mt-3">
        {{-- T-117 — the campaign's own address, not the list it sits in. --}}
        <x-share-button
            :url="route('campaign.public', $campaign)"
            :title="$campaign->title_ar" />
    </div>
    @endunless
</article>
