<div>
    {{--
        T-189 — «نحتاج وضع بي أعلى فوق كلمة الحالات», 29 October, with the
        hadith and the two lines under it written out.

        Their reasoning, in their own words: «هذا من باب التحفيز, عند الوصول
        إلى مرحلة الاختيار تكون حافزًا له على الاستمرار في عملية التبرع». So
        it sits above the heading, where the eye lands before the grid, and
        the attribution travels with it because a hadith without its grading
        is a hadith nobody can check.
    --}}
    @unless ($sponsorships)
    <section class="card mb-6 text-center" aria-labelledby="cases-hadith">
        <p class="text-sm" style="color: var(--text-muted);">{{ __('sanabel.cases_intro.said') }}</p>

        <blockquote id="cases-hadith" class="mt-2 text-lg font-bold leading-relaxed sm:text-xl">
            {{ __('sanabel.cases_intro.hadith') }}
        </blockquote>

        <p class="mt-2 text-xs" style="color: var(--text-muted);">{{ __('sanabel.cases_intro.grading') }}</p>

        <div class="rule-gold my-4" aria-hidden="true"></div>

        <p class="text-sm leading-relaxed">{{ __('sanabel.cases_intro.ordering') }}</p>
        <p class="mt-1.5 text-sm font-semibold" style="color: var(--accent);">
            {{ __('sanabel.cases_intro.choose') }}
        </p>
    </section>
    @endunless

    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            {{-- T-228 — the same list, under the name of the page it is on. --}}
            <h1 class="text-2xl">
                {{ $sponsorships ? __('sanabel.public.sponsorships') : __('sanabel.public.cases') }}
            </h1>
            <p class="mt-1 text-sm" style="color: var(--text-muted);">
                {{ $sponsorships
                    ? __('sanabel.public.sponsorships_count', ['count' => $total])
                    : __('sanabel.public.cases_count', ['count' => $total]) }}
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            {{-- Monthly and one-time are two separate lists, as the donor UI requires. --}}
            <div
                class="inline-flex overflow-hidden rounded-xl border p-1"
                style="border-color: var(--border); background-color: var(--card);"
                role="tablist"
                aria-label="{{ __('sanabel.beneficiary.support_type') }}"
            >
                {{-- T-189 — «جميع الحالات, دعم شهري, دعم لمرة واحدة». --}}
                @foreach (['all', 'monthly', 'one_time'] as $type)
                    <button
                        type="button"
                        role="tab"
                        aria-selected="{{ $supportType === $type ? 'true' : 'false' }}"
                        wire:click="$set('supportType', '{{ $type }}')"
                        class="rounded-lg px-4 py-1.5 text-sm font-medium transition"
                        @style([
                            'background-color: var(--accent); color: var(--accent-contrast)' => $supportType === $type,
                            'color: var(--text-muted)' => $supportType !== $type,
                        ])
                    >{{ $type === 'all' ? __('sanabel.public.support_all') : __('sanabel.masked.need_type.' . $type) }}</button>
                @endforeach
            </div>

            {{-- T-98 — «زكاة مستحقة»: the files a zakat payment may be spent on.
                 A switch rather than a third tab, because it narrows either
                 list rather than replacing them. --}}
            <button
                type="button"
                wire:click="$toggle('zakat')"
                aria-pressed="{{ $zakat ? 'true' : 'false' }}"
                class="rounded-xl border px-4 py-2 text-sm font-medium transition"
                @style([
                    'border-color: var(--border); background-color: var(--card); color: var(--text-muted)' => ! $zakat,
                    'border-color: var(--accent); background-color: var(--accent); color: var(--accent-contrast)' => $zakat,
                ])
            >{{ __('sanabel.public.zakat_only') }}</button>

            <label class="sr-only" for="region-filter">{{ __('sanabel.beneficiary.region') }}</label>
            <select id="region-filter" wire:model.live="regionId" class="field w-48">
                <option value="">{{ __('sanabel.public.all_regions') }}</option>
                @foreach ($regions as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        </div>
    </div>

    {{--
        T-483 — «ضروري نحتاج امكانية البحث برقم الملف في الحالات و الكفالات،
        و الفزعات», 15 December. A row of its own and the full width of a
        telephone, because the number is what they read off a card or a
        message and type in whole; it narrows whatever the filters above
        already chose, and it searches only the files this page shows.
    --}}
    <form class="mb-6" role="search" wire:submit="$refresh">
        <label for="file-search" class="sr-only">{{ __('sanabel.public.file_search') }}</label>
        <div class="flex items-center gap-2 sm:max-w-md">
            <input
                id="file-search"
                type="search"
                wire:model.live.debounce.500ms="file"
                placeholder="{{ __('sanabel.public.file_search') }}"
                autocomplete="off"
                dir="auto"
                maxlength="40"
                class="field min-w-0 flex-1"
            >
            @if ($searching)
                <button type="button" wire:click="$set('file', '')" class="btn-secondary shrink-0">
                    {{ __('sanabel.public.file_search_clear') }}
                </button>
            @endif
        </div>
    </form>

    {{--
        T-208 — «وموجود فلتر للكفلات», 1 November, and T-228 the same day:
        «مابدنا الكفالات, تظهر في الحالات».

        A row of its own rather than a fourth control crammed into the line
        above: these are the association's own doors, and a donor who came to
        sponsor an orphan should meet them before the grid rather than hunt
        for a select box. It is drawn on the sponsorships page and nowhere
        else — on the list of cases there are no doors to draw.

        And only when the association publishes the words at all: the filter
        and the badge are the same disclosure (rule 2), so they are behind
        the same switch.
    --}}
    @if (filled($kinds))
        <div
            class="mb-6 flex flex-wrap items-center gap-2"
            role="group"
            aria-label="{{ __('sanabel.public.sponsorship_kind_filter') }}"
        >
            <span class="text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.public.sponsorship_kind_filter') }}
            </span>

            <button
                type="button"
                wire:click="$set('kind', null)"
                aria-pressed="{{ $kind === null ? 'true' : 'false' }}"
                class="rounded-full border px-3.5 py-1.5 text-sm font-medium transition"
                @style([
                    'border-color: var(--border); background-color: var(--card); color: var(--text-muted)' => $kind !== null,
                    'border-color: var(--accent); background-color: var(--accent); color: var(--accent-contrast)' => $kind === null,
                ])
            >{{ __('sanabel.public.sponsorship_kind_any') }}</button>

            @foreach ($kinds as $key => $label)
                <button
                    type="button"
                    wire:click="$set('kind', '{{ $key }}')"
                    aria-pressed="{{ $kind === $key ? 'true' : 'false' }}"
                    class="rounded-full border px-3.5 py-1.5 text-sm font-medium transition"
                    @style([
                        'border-color: var(--border); background-color: var(--card); color: var(--text-muted)' => $kind !== $key,
                        'border-color: var(--accent); background-color: var(--accent); color: var(--accent-contrast)' => $kind === $key,
                    ])
                >{{ $label }}</button>
            @endforeach
        </div>
    @endif

    <div wire:loading.class="opacity-50" class="transition-opacity">
        @if ($cases->isEmpty())
            {{-- T-208 — an empty list says which filter emptied it, so the
                 donor knows there is a chip to let go of. --}}
            <x-empty-state :title="match (true) {
                // T-483 — one answer for a number that does not exist and a
                // file this page does not show, so neither tells the other.
                $searching => __('sanabel.public.file_search_none'),
                $kind !== null => __('sanabel.public.sponsorship_kind_empty', ['kind' => $kinds[$kind] ?? '']),
                $zakat => __('sanabel.public.zakat_only_empty'),
                $sponsorships => __('sanabel.public.no_sponsorships'),
                default => __('sanabel.public.no_cases'),
            }" />
        @else
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($cases as $case)
                    <x-masked-case-card :case="$case" :rates="$rates">
                        @if ($sponsorships)
                            {{--
                                T-210 — no giving box here yet. The basket
                                funds a family's monthly need, which is not
                                what a sponsorship costs, and offering it
                                under this heading would be the very thing
                                they wrote to stop. The file's own page is
                                the way through until the sponsorship has a
                                path of its own.
                            --}}
                        @elseif (auth()->user()?->isFamily())
                            {{-- T-220 — «حساب عيلة وبدها تتبرع؟ هاد الخيار
                                 مرفوض وغير ممكن». It used to fall through to
                                 the invitation below. --}}
                        @elseif (auth()->user()?->givesAsThemselves())
                            <livewire:add-to-basket
                                :file-number="$case['file_number']"
                                :remaining="$case['remaining_amount']"
                                :target-remaining="$case['target_remaining'] ?? 0"
                                :coverage-month="$case['coverage_month'] ?? null"
                                :key="'basket-' . $case['file_number'] . '-' . ($case['coverage_month'] ?? '')"
                            />

                            {{-- T-180 — keep this family, to come back to. Under
                                 the giving box, not over it: the card is an
                                 invitation to give first. --}}
                            <div class="mt-2">
                                <livewire:favourite-toggle
                                    :file-number="$case['file_number']"
                                    :key="'fav-' . $case['file_number']"
                                />
                            </div>
                        @else
                            {{--
                                T-168 — «تبرعات الملفات بالالوان ونسبة الانجاز
                                تعامل نفس معاملة الحملات, وحتى زر التبرع الان
                                نفس موضوع», 31 October.

                                The campaign cards were answered in T-123: the
                                word «تبرع» belongs to every visitor, and the
                                account is what a pledge needs, not what the
                                invitation needs. A family's card still read
                                «سجل الدخول للتبرع» — a door with its own
                                condition written on it. It reads the same as a
                                campaign's now: the invitation first, and the
                                account underneath it as the way to put your own
                                name on the gift.
                            --}}
                            <div class="space-y-2">
                                {{-- T-370 — with this file in the address.
                                     Without it the invitation above was
                                     honest about everything except where the
                                     money went: it arrived general, and this
                                     card's bar stayed where it was. --}}
                                <a href="{{ route('donate.general', ['case' => $case['file_number']]) }}"
                                   class="btn-primary block w-full text-center no-underline">
                                    {{ __('sanabel.public.donate_now') }}
                                </a>

                                {{-- T-369 ثمَّ T-399 — ولم يبقَ هنا إلّا
                                     الزائر: الأسرةُ رُدَّتْ فوق, والموظّفُ
                                     صارَ يرى الصندوقَ نفسَه. --}}
                                <p class="text-center text-xs" style="color: var(--text-muted);">
                                    <a href="{{ route('login') }}" style="color: var(--accent);">
                                        {{ __('sanabel.public.login') }}
                                    </a>
                                    {{ __('sanabel.public.earmark_needs_account') }}
                                </p>
                            </div>
                        @endif

                        {{-- The opportunity's own address, and a way to send it
                             on. T-102 — it used to be labelled «تبرع الآن», the
                             same words as the button directly above it, so the
                             family's own page read as a second donate button and
                             nobody opened it. --}}
                        <div class="mt-2 flex items-center gap-2">
                            <a href="{{ route('opportunity', $case['file_number']) }}"
                               class="btn-secondary flex-1 justify-center gap-1 no-underline">
                                {{ __('sanabel.public.more_info') }}
                                <x-brand.icon name="chevron-left" class="h-4 w-4" />
                            </a>

                            @if ($case['can_share'] ?? true)
                                <x-share-button
                                    :url="route('opportunity', $case['file_number'])"
                                    :title="__('sanabel.share.case_title', ['need' => $case['need_type_label'], 'area' => $case['area_ar']])" />
                            @endif
                        </div>
                    </x-masked-case-card>
                @endforeach
            </div>

            @if ($hasMore)
                <div class="mt-8 text-center">
                    <button type="button" wire:click="nextPage" class="btn-secondary">
                        {{ __('sanabel.public.load_more') }}
                    </button>
                </div>
            @endif
        @endif
    </div>
</div>
