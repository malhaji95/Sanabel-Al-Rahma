@extends('layouts.app')

{{--
    T-89 — the home page the association approved on 13 October.

    Nothing on it is written here: the slides are banners, the offers, the ways
    to give and the promises are content cards, the two appeals are published
    campaigns, the figures are counted from the files themselves, and the two
    closing cards are CMS pages. The template says where things go and what
    they look like; the association says what they are.
--}}

@section('content')
    {{-- T-294 — the page's one heading. It is not drawn: the slides used to
         carry it, and there are five of them, so the page claimed five
         headings and a reader moving by heading was told the same thing five
         times. The slides are promotions, the association's name is what the
         page is. --}}
    <h1 class="sr-only">{{ __('sanabel.app_name') }}</h1>

    {{-- ---------- the hero ---------------------------------------------- --}}
    @if ($banners->isNotEmpty())
        {{-- T-327 — their approved page runs the hero the whole width of the
             window and lets the artwork keep its own 8:3, rather than setting
             it in a rounded card inside the column like every other band.
             The logical margins pull it out of the column in both directions,
             so the same rule serves the Arabic page and a left-to-right one. --}}
        <section
            class="relative overflow-hidden"
            style="margin-inline: calc(50% - 50vw); width: 100vw;"
            {{-- T-99 — «بنرات متحركة»: it advances by itself every six seconds,
                 and stops the moment a reader points at it or tabs into it, so
                 the slide does not move out from under somebody reading it.
                 A browser asked to reduce motion is left alone. --}}
            x-data="{
                slide: 0,
                count: {{ $banners->count() }},
                timer: null,
                start() {
                    if (this.count < 2 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
                    this.timer = setInterval(() => { this.slide = (this.slide + 1) % this.count }, 6000)
                },
                stop() { clearInterval(this.timer) },
            }"
            x-init="start()"
            x-on:mouseenter="stop()"
            x-on:mouseleave="start()"
            x-on:focusin="stop()"
            aria-roledescription="carousel"
            aria-label="{{ __('sanabel.public.hero_carousel') }}"
        >
            {{-- T-311 — «ليش عند تبديل الشرائح تظهر بهاد الشكل كأنه في خلل».
                 Each slide used to sit in the page's flow, and the crossfade
                 keeps the leaving slide displayed for its 400ms. So for those
                 400ms two slides were in the flow at once and the hero grew to
                 twice its height, one picture stacked under the other.

                 The slides now lie on top of one another inside one track of
                 fixed height. The heights T-107 settled are the track's, so
                 the hero is that tall whichever slide is showing, and whether
                 one is leaving or none at all. --}}
            {{-- T-311 kept the track a fixed height so two slides never stack.
                 T-327 keeps the track and changes the measure: the artwork is
                 1920×720, so the track is 8:3 and the picture is never cropped
                 at any width. --}}
            <div class="relative aspect-[8/3] w-full">
            @foreach ($banners as $index => $banner)
                {{-- T-295 — «الشريط بيختفي بعد ما بدّل الشريحة».
                     The slides after the first were held back with Tailwind's
                     `hidden`, so the page would not flash all six before
                     Alpine booted. But `x-show` only ever writes and clears
                     the element's own `display`; it cannot take a class off.
                     So the moment the carousel advanced, slide 0 was given
                     `display:none` and slide 1 had its inline style cleared
                     onto a class that still said `display:none` — and the
                     hero collapsed from 382px to 2 and stayed collapsed
                     until the count wrapped round to nought.

                     The guard it was there for is kept, written the one way
                     `x-show` can undo: inline. With no JavaScript at all the
                     first slide still shows alone, exactly as before. --}}
                <div
                    x-show="slide === {{ $index }}"
                    x-transition.opacity.duration.400ms
                    class="absolute inset-0"
                    @style(['display:none' => $index > 0])
                    role="group"
                    aria-roledescription="slide"
                >
                    @if ($banner->imageUrl())
                        <img
                            src="{{ $banner->imageUrl() }}"
                            {{-- T-310 — a picture that carries the words is
                                 described by them; a photograph behind a
                                 heading is decoration and says nothing. --}}
                            alt="{{ $banner->text_in_image ? $banner->title_ar : '' }}"
                            {{-- T-107 — «البنارات يكون أحجامهم صغيرة … مشان
                                 لما نفتح الموقع على الجوال يكون كل شي واضح»،
                                 16 October. A phone screen is about 650px
                                 tall, and a 260px banner took forty per cent
                                 of it before a reader saw anything else. The
                                 desktop heights are the ones the association's
                                 own asset pack asks for, 300 to 450. --}}
                            class="h-full w-full object-cover"
                            @if ($index === 0) fetchpriority="high" @else loading="lazy" @endif
                        >
                    @else
                        <div class="h-full w-full" style="background-color: var(--accent);"></div>
                    @endif

                    {{-- T-310 — the five wide messages the association sent
                         on 23 November are finished compositions: headline,
                         sentence and button are drawn into the artwork. So the
                         slide is the picture and nothing else, and the whole
                         of it goes where its own painted button promises. --}}
                    @if ($banner->text_in_image)
                        @if ($banner->destination())
                            <a href="{{ $banner->destination() }}"
                               class="absolute inset-0"
                               aria-label="{{ $banner->title_ar }}"></a>
                        @endif
                    @else
                    {{-- The text sits on the picture, so it carries its own
                         scrim: a photograph cannot be relied on for contrast. --}}
                    <div
                        class="absolute inset-0 flex flex-col items-center justify-center gap-2 p-4 text-center sm:gap-4 sm:p-6"
                        style="background: linear-gradient(to left, rgb(0 0 0 / 0.55), rgb(0 0 0 / 0.25));"
                    >
                        <h2 class="text-xl font-bold text-white drop-shadow sm:text-3xl lg:text-4xl">{{ $banner->title_ar }}</h2>

                        {{-- Hidden on a phone rather than wrapped to four
                             lines over the picture: the headline and the
                             button are what the slide is for. --}}
                        @if ($banner->body_ar)
                            <p class="hidden max-w-2xl text-white/90 drop-shadow sm:block sm:text-lg">{{ $banner->body_ar }}</p>
                        @endif

                        <a href="{{ $banner->destination() ?: route('cases.browse') }}"
                           class="btn-primary mt-2 inline-flex items-center gap-2 no-underline">
                            <x-brand.icon name="heart" class="h-4 w-4" />
                            {{ __('sanabel.public.donate_now') }}
                        </a>
                    </div>
                    @endif
                </div>
            @endforeach
            </div>

            @if ($banners->count() > 1)
                <button type="button"
                        x-on:click="slide = (slide + 1) % count"
                        class="absolute end-3 top-1/2 -translate-y-1/2 rounded-full bg-white/80 p-2 text-slate-800 shadow"
                        aria-label="{{ __('sanabel.public.previous_slide') }}">
                    <x-brand.icon name="chevron-right" class="h-5 w-5" />
                </button>

                <button type="button"
                        x-on:click="slide = (slide - 1 + count) % count"
                        class="absolute start-3 top-1/2 -translate-y-1/2 rounded-full bg-white/80 p-2 text-slate-800 shadow"
                        aria-label="{{ __('sanabel.public.next_slide') }}">
                    <x-brand.icon name="chevron-left" class="h-5 w-5" />
                </button>

                <div class="absolute inset-x-0 bottom-4 flex justify-center gap-2">
                    @foreach ($banners as $index => $banner)
                        <button type="button"
                                x-on:click="slide = {{ $index }}"
                                class="h-2.5 w-2.5 rounded-full transition"
                                x-bind:class="slide === {{ $index }} ? 'bg-white' : 'bg-white/50'"
                                aria-label="{{ __('sanabel.public.go_to_slide', ['number' => $index + 1]) }}"></button>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    {{-- ---------- the two promotions -------------------------------------
         T-327 — «اشتغل على نفس الشكل تماما», 26 November.

         These were two small cards: a 144px thumbnail at the start, a
         heading, a line and a button beside it. Their approved page gives
         each one a square picture the width of half the page, and nothing
         else — because the artwork already carries its own heading, its own
         sentence and its own button drawn into it (T-310's rule, on the two
         pictures it was written for).

         So the card is the picture, and the only thing added is the link
         under it. The words live in `alt`, where a reader who cannot see the
         picture still gets them.
    --------------------------------------------------------------------- --}}
    @if ($features->isNotEmpty())
        {{-- T-327 — two to a row on a telephone as well, which is how their
             page draws them. One to a row made each picture most of a screen. --}}
        <div class="mt-6 grid grid-cols-2 gap-3 sm:gap-4">
            @foreach ($features as $feature)
                @php($art = $feature->imageUrl())

                <article class="card overflow-hidden !p-0">
                    @if ($art)
                        {{-- T-355 — a card with no destination of its own falls
                             back to the general donation, which may itself be a
                             door the association has closed. --}}
                        <a href="{{ $feature->link ?: (\App\Services\Features::enabled('general_donation') ? route('donate.general') : route('home')) }}" class="block no-underline">
                            <img src="{{ $art }}"
                                 alt="{{ trim($feature->title_ar.' — '.$feature->body_ar, ' —') }}"
                                 class="aspect-square w-full object-cover" loading="lazy">
                        </a>
                    @else
                        {{-- No artwork yet: the words it would have carried,
                             drawn rather than left as an empty frame. --}}
                        <div class="flex aspect-square w-full flex-col items-center justify-center gap-3 p-6 text-center"
                             style="background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 24%, var(--card)), var(--page));">
                            @if ($feature->icon)
                                <x-brand.icon :name="$feature->icon" class="h-12 w-12" style="color: var(--accent);" />
                            @endif

                            <h2 class="text-xl font-bold" style="color: var(--accent);">{{ $feature->title_ar }}</h2>

                            @if ($feature->body_ar)
                                <p class="text-sm leading-relaxed" style="color: var(--text-muted);">{{ $feature->body_ar }}</p>
                            @endif

                            @if ($feature->link)
                                <a href="{{ $feature->link }}" class="btn-primary inline-flex items-center gap-2 no-underline">
                                    <x-brand.icon name="heart" class="h-4 w-4" />
                                    {{ __('sanabel.public.donate_now') }}
                                </a>
                            @endif
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif

    {{-- ---------- the figures --------------------------------------------
         T-99 — each counter has its own switch on the settings screen, so the
         association turns one off without losing the rest. The money ones read
         verified transfers only: a pending one is not a donation yet, and a
         figure on the front page that counted it would be a claim the books
         cannot support.

         T-183 — and it moves while the page is open. The strip is a Livewire
         component now; the switches, the figures and the words are the same.
    --------------------------------------------------------------------- --}}
    {{-- T-327 — their approved page gives the figures a heading, a line
         under it and a band of their own, rather than a strip with no name
         on it between two pictures. --}}
    <section id="numbers" class="mt-10 scroll-mt-24">
        <h2 class="text-xl">{{ __('sanabel.public.numbers_heading') }}</h2>
        <p class="mb-4 mt-1 text-sm" style="color: var(--text-muted);">
            {{ __('sanabel.public.numbers_lead') }}
        </p>

        <livewire:platform-counters />
    </section>

    {{-- ---------- today's appeals ---------------------------------------- --}}
    <section class="mt-10">
        {{-- T-103 — the heading alone. «عرض جميع الحالات» used to sit beside
             it, above the three cards it was meant to follow, and the
             association asked for it under them: a visitor asks for more only
             after reading what is there. --}}
        <h2 class="mb-4 inline-flex items-center gap-2 text-xl">
            <x-brand.icon name="heart" class="h-5 w-5" style="color: var(--accent);" />
            {{ __('sanabel.public.needs_you_today') }}
        </h2>

        {{--
            T-109 — the families, and only the families.

            The campaigns used to take the first two places in this row, on
            the reasoning that they are written and published so they carry a
            title and a picture while a family's card cannot (rule 2). The
            association corrected that on 17 October: «هذه ليست حالات فقراء،
            هذه الحملات. في البداية المفروض يكون حالات الفقراء، والحملات تكون
            تحت». A roof repair is a project; the heading above this row
            promises households.
        --}}
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @forelse ($cases->take(3) as $case)
                <x-masked-case-card :case="$case" illustration>
                    {{-- T-207 — «هون ما في يحط المبلغ ويحط إضافة بالسلة…
                         هون احنا نحتاج متل هيك, إنه يقدر يحط المبلغ»,
                         30 October.

                         The same box the list at /cases carries. A donor who
                         meets a family on the front page had to open the
                         file, then the list, before they could give; and the
                         «تبرع الآن» tile beside these cards goes straight to
                         the payment page, which is a different thing and not
                         a replacement for it. --}}
                    @if (auth()->check() && ! auth()->user()->isFamily())
                        <livewire:add-to-basket
                            :file-number="$case['file_number']"
                            :remaining="$case['remaining_amount']"
                            :target-remaining="$case['target_remaining'] ?? 0"
                            :coverage-month="$case['coverage_month'] ?? null"
                            :key="'home-basket-' . $case['file_number'] . '-' . ($case['coverage_month'] ?? '')"
                        />
                    @endif

                    <a href="{{ route('opportunity', $case['file_number']) }}"
                       class="btn-secondary mt-2 w-full justify-center gap-1 no-underline">
                        {{ __('sanabel.public.more_info') }}
                        <x-brand.icon name="chevron-left" class="h-4 w-4" />
                    </a>
                </x-masked-case-card>
            @empty
                {{--
                    T-265 — the heading promises households, so when there are
                    none it says so rather than opening on an empty strip of
                    page. The same answer «الأخبار» gives three sections down,
                    and the one every list on this site gives.

                    It is the state the front page is in on the morning of a
                    launch, before the first file is published, and on any day
                    the association has nothing open for a donor to take.
                --}}
                <p class="text-sm sm:col-span-2 lg:col-span-3" style="color: var(--text-muted);">
                    {{ __('sanabel.public.no_open_cases') }}
                </p>
            @endforelse
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-center gap-3">
            <a href="{{ route('cases.browse') }}" class="btn-secondary inline-flex items-center gap-1 no-underline">
                {{ __('sanabel.public.all_cases') }}
                <x-brand.icon name="chevron-left" class="h-4 w-4" />
            </a>

            {{-- T-228 — the sponsorships have a page of their own, so there
                 is somewhere to send the donor who came for one kind of
                 family. Drawn only when there are doors to walk through. --}}
            @if (filled($sponsorshipDoors ?? []))
                @feature('sponsorships')
                <a href="{{ route('sponsorships.browse') }}" class="btn-secondary inline-flex items-center gap-1 no-underline">
                    {{ __('sanabel.public.all_sponsorships') }}
                    <x-brand.icon name="chevron-left" class="h-4 w-4" />
                </a>
                @endfeature
            @endif
        </div>
    </section>

    {{-- ---------- the campaigns, under the families ----------------------- --}}
    @if ($campaigns->isNotEmpty())
        {{-- T-431 — «أقترح الحركة التلقائية الهادئة كل 5–7 ثوانٍ، مع إمكانية
             السحب اليدوي، وتوقف الحركة عند التفاعل مع البطاقة، وإمكانية تعطيل
             الحركة ا…» — their message was cut off; the switch is read as
             «من لوحة التحكم».

             The band is a row that scrolls. It moves one card at a time by
             itself, every `campaigns_autoplay_seconds` (six out of the box,
             three to fifteen on the settings screen), and back to the first
             card at the end. It stops while a reader points at it, touches it
             or tabs into it, and the full interval starts over once they
             leave. `campaigns_autoplay` switches the motion off; a browser
             asked to reduce motion is never moved. By hand it slides either
             way: a finger, a trackpad or the keyboard scroll it natively, and
             a mouse drags it — a drag is not a click on the card under it.

             Right to left: the browser counts scrollLeft from nought down
             into the negatives, so "next" is a step to the left and the
             first card is always at nought. --}}
        <section
            id="campaigns"
            class="mt-10 scroll-mt-24"
            x-data="{
                ms: {{ (int) $campaignAutoplayMs }},
                timer: null,
                drag: null,
                moved: false,
                hover: false,
                {{-- T-447 — one refusal for every reason to hold still, so the
                     end of one (the mouse leaving) cannot restart a band that
                     another (focus inside it) is still holding. --}}
                start() {
                    this.stop()
                    if (! this.ms || this.hover || this.$root.contains(document.activeElement)) return
                    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
                    this.timer = setInterval(() => this.advance(), this.ms)
                },
                stop() { clearInterval(this.timer); this.timer = null },
                advance() {
                    const track = this.$refs.track, card = track.firstElementChild
                    if (! card) return
                    const style = getComputedStyle(track)
                    const step = card.getBoundingClientRect().width + (parseFloat(style.columnGap) || 0)
                    if (Math.abs(track.scrollLeft) + track.clientWidth >= track.scrollWidth - 2) {
                        track.scrollTo({ left: 0, behavior: 'smooth' })
                    } else {
                        track.scrollBy({ left: style.direction === 'rtl' ? -step : step, behavior: 'smooth' })
                    }
                },
                {{-- A mouse only: a tap raises pointerenter too and, with no
                     pointerleave after it on a touch screen, would hold the
                     band still for good. Touch has its own pair below. --}}
                enter(e) {
                    if (e.pointerType !== 'mouse') return
                    this.hover = true
                    this.stop()
                },
                leave(e) {
                    if (e.pointerType !== 'mouse') return
                    this.hover = false
                    this.start()
                },
                down(e) {
                    this.moved = false
                    if (e.pointerType !== 'mouse') return
                    this.drag = { x: e.clientX, left: this.$refs.track.scrollLeft }
                    this.moved = false
                    this.$refs.track.style.scrollSnapType = 'none'
                },
                move(e) {
                    if (! this.drag) return
                    const dx = e.clientX - this.drag.x
                    if (Math.abs(dx) > 5) this.moved = true
                    this.$refs.track.scrollLeft = this.drag.left - dx
                },
                up() {
                    if (! this.drag) return
                    this.drag = null
                    this.$refs.track.style.scrollSnapType = ''
                    {{-- After the click this release may still raise, which
                         swallow() takes; a drag let go outside the band raises
                         none, and the next real click must not be eaten. --}}
                    setTimeout(() => { this.moved = false })
                },
                swallow(e) {
                    if (! this.moved) return
                    e.preventDefault()
                    e.stopPropagation()
                    this.moved = false
                },
            }"
            x-init="start()"
            x-on:pointerenter="enter($event)"
            x-on:pointerleave="leave($event)"
            x-on:focusin="stop()"
            x-on:focusout="$el.contains($event.relatedTarget) || start()"
            x-on:touchstart.passive="stop()"
            x-on:touchend="start()"
            x-on:touchcancel="start()"
            aria-roledescription="carousel"
            aria-label="{{ __('sanabel.public.campaigns_carousel') }}"
        >
            <h2 class="mb-4 inline-flex items-center gap-2 text-xl">
                <x-brand.icon name="hand-heart" class="h-5 w-5" style="color: var(--brand-gold);" />
                {{ __('sanabel.public.open_campaigns') }}
            </h2>

            <p class="-mt-2 mb-4 text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.public.campaigns_lead') }}
            </p>

            {{-- T-327 drew four to a view on a desktop and two on a telephone.
                 T-467 — «بنر الفزعة صغير وجدا … يصبح حد ادنى بي حجم أبواب
                 العطاء», 15 December: two to a phone left their 1200×500
                 banner 131×55 pixels, the words on it unreadable, under door
                 pictures of 171×96. Now one to a phone with the next one
                 showing at the edge, so it still reads as a band to swipe,
                 two from a tablet and three on a desktop: at every width the
                 banner is at least as wide and as tall as a door's picture.
                 How many are actually there is the association's: the band
                 fills with whatever is published and active, up to eight
                 (T-431). --}}
            <div x-ref="track"
                 class="flex snap-x snap-mandatory gap-3 overflow-x-auto pb-2 sm:gap-4"
                 x-bind:class="{ 'select-none': drag }"
                 x-on:pointerdown="down($event)"
                 x-on:pointermove="move($event)"
                 x-on:pointerup="up()"
                 x-on:pointercancel="up()"
                 x-on:pointerleave="up()"
                 x-on:click.capture="swallow($event)"
                 x-on:dragstart.prevent>
                @foreach ($campaigns as $campaign)
                    <div class="shrink-0 snap-start basis-[85%] md:basis-[calc((100%_-_1rem)/2)] lg:basis-[calc((100%_-_2rem)/3)]">
                        <x-campaign-card :campaign="$campaign" compact />
                    </div>
                @endforeach
            </div>

            <div class="mt-5 text-center">
                @feature('campaigns')
                <a href="{{ route('campaigns.public') }}" class="btn-secondary inline-flex items-center gap-1 no-underline">
                    {{ __('sanabel.public.all_campaigns') }}
                    <x-brand.icon name="chevron-left" class="h-4 w-4" />
                </a>
                @endfeature
            </div>
        </section>
    @endif

    {{-- ---------- the ways to give, with the six promises between them ----
         T-407 — «وهذا الي تكون بي الوسط بي أبواب العطاء يكون 4 في اعلى و4
         الأسفل … وبينهم: ما الذي يجعل عطاءك مع سنابل الوفاء مختلفا»,
         12 December.

         This reverses T-327, and deliberately. On 26 November their own
         approved file carried the eight doors together and we put them
         together; they have read the page since and asked, in their own
         words and naming the artwork, for the promises to sit in the middle
         of them. The reason they gave then still holds — a reader choosing
         between doors wants to see them — so the heading, the lead and the
         band stay one section, and only the promises come inside it.

         A picture that carries words is unreadable to a screen reader and
         invisible to a search engine, so the six headings follow it in text
         that is there for both and drawn for neither. The rows are still the
         association's, which is what keeps that list true when they edit one.
    --------------------------------------------------------------------- --}}
    @if ($tiles->isNotEmpty())
        <section id="zakat" class="mt-10 scroll-mt-24">
            <h2 class="text-xl">{{ __('sanabel.public.giving_doors') }}</h2>
            <p class="mb-4 mt-1 text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.public.giving_doors_lead') }}
            </p>

            <x-home.tiles :tiles="$tiles->take(4)" />

            <div id="features" class="mt-10 scroll-mt-24">
                <img src="{{ asset('images/home/features-six.webp') }}"
                     alt="{{ __('sanabel.public.principles_six') }}"
                     class="mx-auto w-full max-w-3xl rounded-2xl" loading="lazy">

                @if ($advantages->isNotEmpty())
                    <ul class="sr-only">
                        @foreach ($advantages as $advantage)
                            <li>{{ $advantage->title_ar }}@if ($advantage->body_ar) — {{ $advantage->body_ar }}@endif</li>
                        @endforeach
                    </ul>
                @endif
            </div>

            @if ($tiles->count() > 4)
                <x-home.tiles :tiles="$tiles->skip(4)" class="mt-10" />
            @endif
        </section>
    @endif

    {{-- ---------- the health path ------------------------------------------
         T-150 — «هذا البنر الرئيسي للمسار الصحي … ممكن يكون فوق من نحن على عرض
         الشاشة», so: full width, directly above the association's own cards.

         «ساهم في العلاج» opens the donation page. Money given there reaches
         the association's fund like every other transfer, and the association
         spends it on the path — the domain has two kinds of donation and
         admits no third (docs/03-rules.md).

         «ساهم كمزود خدمة» has no page of its own yet: a provider is entered
         from the panel, and a public sign-up is part of the health path's
         second and third stages. Until it is built the button opens «تواصل
         معنا», so nothing on the banner leads nowhere.

         T-327 — a heading, a line and the three buttons their page sets under
         the picture.
    --------------------------------------------------------------------- --}}
    <section id="health" class="mt-10 scroll-mt-24">
        <h2 class="text-xl">{{ __('sanabel.public.health_path_heading') }}</h2>
        <p class="mb-4 mt-1 text-sm" style="color: var(--text-muted);">
            {{ __('sanabel.public.health_path_lead') }}
        </p>

        <x-home.health-path-banner
            :treatment="\App\Services\Features::enabled('general_donation') ? route('donate.general') : route('cases.browse')"
            :provider="route('page', 'contact')"
        />

        <div class="mt-4 flex flex-wrap items-center justify-center gap-3">
            @feature('general_donation')
            <a href="{{ route('donate.general') }}" class="btn-primary no-underline">
                {{ __('sanabel.public.health_support') }}
            </a>
            @endfeature
            <a href="{{ route('page', 'contact') }}" class="btn-secondary no-underline">
                {{ __('sanabel.public.health_provider_signup') }}
            </a>
            <a href="{{ route('page', 'how-we-work') }}" class="btn-secondary no-underline">
                {{ __('sanabel.public.path_learn_more') }}
            </a>
        </div>
    </section>

    {{-- ---------- the volunteer path --------------------------------------
         T-494 — «ورح نرسل لكم بنر المسار التطوعي لإضافته على الصفحة الرئيسية
         بنفس ترتيب المسار الصحي», 16 December. Directly under the health
         path, in its shape: a heading, a line, the picture, and the buttons
         under it. Every word, the picture and the link are a row the content
         manager edits («بنر المسار التطوعي»), and the band waits for the
         picture: none is drawn until the artwork is uploaded.

         It is shown with the door shut too: the picture leads to /volunteer,
         which says the registration is closed. The join button is drawn only
         while the door is open and the volunteer page is not «قيد التجهيز».
    --------------------------------------------------------------------- --}}
    @if ($volunteerBanner)
        <x-home.path-banner
            :card="$volunteerBanner"
            anchor="volunteer"
            :link="$volunteerBanner->link ?: route('page', 'volunteer')"
            :more="__('sanabel.public.path_learn_more')"
        >
            @feature('volunteering')
                @unless ($volunteerPagePreparing)
                    <a href="{{ route('volunteer.join') }}" class="btn-primary no-underline">
                        {{ __('sanabel.public.volunteer_join') }}
                    </a>
                @endunless
            @endfeature
        </x-home.path-banner>
    @endif

    {{-- ---------- «أطلق حملتك» ---------------------------------------------
         T-495 — «بنر المسار التطوعي وأطلق حملتك سيكون مثل المسار الصحي»,
         16 December. Right after the volunteer path, in the same shape and
         from the same kind of row («بنر أطلق حملتك»), hidden until the
         content manager uploads the artwork, and with the campaigns door:
         the controller draws nothing while فزعة is closed, wherever the row
         points. Launching a campaign is «قيد التجهيز», so the band offers
         nothing to do yet — only «اعرف أكثر», to its page.
    --------------------------------------------------------------------- --}}
    @if ($launchCampaignBanner)
        <x-home.path-banner
            :card="$launchCampaignBanner"
            anchor="launch-campaign"
            :link="$launchCampaignBanner->link ?: route('page', 'launch-campaign')"
            :more="__('sanabel.public.launch_campaign_more')"
        />
    @endif

    {{-- ---------- the sufficiency path -------------------------------------
         T-327 — a band of its own, which it never had on this page. Its
         banner was one slide of the carousel among eleven, and their page
         gives it the same standing as the health path: heading, picture, and
         the two buttons under it.
    --------------------------------------------------------------------- --}}
    <section id="kifaya" class="mt-10 scroll-mt-24">
        <h2 class="text-xl">{{ __('sanabel.public.kifaya_heading') }}</h2>

        <a href="{{ route('page', 'sufficiency-path') }}" class="mt-4 block no-underline">
            <img src="{{ asset('images/banners/sufficiency-path.webp') }}"
                 alt="{{ __('sanabel.public.kifaya_image_alt') }}"
                 class="w-full rounded-2xl" loading="lazy">
        </a>

        <div class="mt-4 flex flex-wrap items-center justify-center gap-3">
            @feature('general_donation')
            <a href="{{ route('donate.general') }}" class="btn-primary no-underline">
                {{ __('sanabel.public.kifaya_support') }}
            </a>
            @endfeature
            <a href="{{ route('page', 'sufficiency-path') }}" class="btn-secondary no-underline">
                {{ __('sanabel.public.path_learn_more') }}
            </a>
        </div>
    </section>

    {{-- ---------- know us --------------------------------------------------
         T-327 — two cards became six doors, which is what their page draws.
         Every one of them is a page the association already writes; the line
         under each heading is a row it edits.
    --------------------------------------------------------------------- --}}
    @if ($aboutTiles->isNotEmpty())
        <section id="about" class="mt-10 scroll-mt-24">
            <h2 class="text-xl">{{ __('sanabel.public.know_us') }}</h2>
            <p class="mb-4 mt-1 text-sm" style="color: var(--text-muted);">
                {{ __('sanabel.public.know_us_lead') }}
            </p>

            <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-3">
                @foreach ($aboutTiles as $tile)
                    <a href="{{ $tile->link }}" class="card-interactive block text-center no-underline">
                        @if ($tile->icon)
                            <x-brand.icon :name="$tile->icon" class="mx-auto mb-2 h-7 w-7" style="color: var(--accent);" />
                        @endif

                        <h3 class="text-base">{{ $tile->title_ar }}</h3>

                        @if ($tile->body_ar)
                            <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ $tile->body_ar }}</p>
                        @endif

                        <span class="mt-2 inline-block text-xs" style="color: var(--accent);">
                            {{ __('sanabel.public.know_more') }}
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    {{-- ---------- the four questions a first donation asks ------------------
         T-327 — a band their page carries and this one never had.

         Folded, as they drew them. They were written open here first, on the
         reasoning that a reader who must open each one to see whether it
         answers them opens none; but «اشتغل على نفس الشكل تماما» was the
         instruction, and on a telephone four open answers are most of a
         screen. `<details>` and not a script: it folds and unfolds with no
         JavaScript at all, and a printed page shows every answer.
    --------------------------------------------------------------------- --}}
    @if ($homeFaq->isNotEmpty())
        <section id="faq" class="mt-10 scroll-mt-24">
            <h2 class="mb-4 text-xl">{{ __('sanabel.public.donor_questions') }}</h2>

            <div class="space-y-3">
                @foreach ($homeFaq as $question)
                    <details class="card group">
                        <summary class="flex cursor-pointer items-center gap-2 text-base font-semibold marker:content-none">
                            <x-brand.icon name="chevron-left" class="h-4 w-4 shrink-0 transition group-open:-rotate-90"
                                          style="color: var(--accent);" />
                            {{ $question->title_ar }}
                        </summary>

                        @if ($question->body_ar)
                            <p class="mt-2 text-sm leading-relaxed" style="color: var(--text-muted);">
                                {{ $question->body_ar }}
                            </p>
                        @endif
                    </details>
                @endforeach
            </div>

            <a href="{{ route('page', 'faq') }}"
               class="mt-4 inline-flex items-center gap-1 text-sm no-underline" style="color: var(--accent);">
                {{ __('sanabel.public.all_faq') }}
                <x-brand.icon name="chevron-left" class="h-4 w-4" />
            </a>
        </section>
    @endif

    {{-- ---------- the news --------------------------------------------------
         T-327 — it used to be a third of a row beside the association's two
         cards. Their page gives it a band of its own at the foot, so it has
         one.
    --------------------------------------------------------------------- --}}
    <section id="news" class="mt-10 scroll-mt-24">
        <div class="flex items-end justify-between gap-3">
            <div>
                <h2 class="text-xl">{{ __('sanabel.public.news_updates') }}</h2>
                <p class="mt-1 text-sm" style="color: var(--text-muted);">
                    {{ __('sanabel.public.news_lead') }}
                </p>
            </div>

            <a href="{{ route('news') }}" class="shrink-0 text-sm no-underline" style="color: var(--accent);">
                {{ __('sanabel.public.more') }}
            </a>
        </div>

        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            @forelse ($posts as $post)
                <article class="card flex items-start gap-3">
                    @if ($post->image)
                        <img src="{{ Storage::disk('public')->url($post->image) }}" alt=""
                             class="h-16 w-24 shrink-0 rounded-lg object-cover" loading="lazy">
                    @endif

                    <div class="min-w-0">
                        <a href="{{ route('post', $post->slug) }}" class="text-sm font-medium no-underline">
                            {{ $post->title_ar }}
                        </a>
                        <p class="tabular mt-1 text-xs" style="color: var(--text-muted);" dir="ltr">
                            {{ $post->published_at?->format('Y/m/d') }}
                        </p>
                    </div>
                </article>
            @empty
                <p class="card text-sm sm:col-span-2" style="color: var(--text-muted);">
                    {{ __('sanabel.public.no_news') }}
                </p>
            @endforelse
        </div>
    </section>
@endsection
