<!DOCTYPE html>
{{-- Arabic, right-to-left, on every page. --}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="rtl" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="{{ config('brand.colors.primary') }}">
    <meta name="description" content="@yield('description', config('brand.tagline_ar'))">

    <title>@hasSection('title')@yield('title') — {{ __('sanabel.app_name') }}@else{{ __('sanabel.app_name') }}@endif</title>

    {{-- The card a shared link draws in WhatsApp or on Facebook. It carries the
         platform's own name and artwork and a general line about the kind of
         help needed — never a family's name, picture, area detail or document.
         A page overrides only the title and the line; the image is always ours. --}}
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ __('sanabel.app_name') }}">
    {{-- A page whose address is a secret (T-442) names the site instead. --}}
    <meta property="og:url" content="@yield('share_url', url()->current())">
    <meta property="og:title" content="@yield('share_title', __('sanabel.app_name'))">
    <meta property="og:description" content="@yield('share_description', config('brand.tagline_ar'))">
    <meta property="og:image" content="{{ url(config('brand.logo.full')) }}">
    <meta name="twitter:card" content="summary_large_image">

    {{-- The symbol alone, as the identity guide requires for icons. --}}
    <link rel="icon" type="image/png" href="{{ config('brand.icons.favicon') }}">
    <link rel="apple-touch-icon" href="{{ config('brand.icons.apple_touch') }}">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="min-h-screen">
    {{-- Colour scheme is resolved before paint so a dark-mode reader never sees a flash of light. --}}
    <script>
        (() => {
            const stored = localStorage.getItem('sanabel-theme')
            const dark = stored ? stored === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches
            document.documentElement.classList.toggle('dark', dark)
        })()
    </script>

    <a href="#main" class="btn-primary sr-only focus:not-sr-only focus:absolute focus:top-3 focus:start-3 focus:z-50">
        {{ __('sanabel.public.skip_to_content') }}
    </a>

    <header
        x-data="{ drawer: false }"
        x-on:keydown.escape.window="drawer = false"
        class="sticky top-0 z-40 border-b backdrop-blur"
        style="border-color: var(--border); background-color: color-mix(in srgb, var(--page) 85%, transparent);"
    >
        <div class="mx-auto flex max-w-6xl items-center gap-4 px-4 py-3">
            {{-- T-99 — the association asked on 15 October for the approved
                 logo itself in the bar and the footer, not the name-only
                 version. The supplied artwork is a stacked lockup (symbol over
                 the name over the line), so in a bar it is given height rather
                 than width: 48px keeps the name legible without making the
                 sticky header a third of a phone screen. A horizontal lockup,
                 if the designer supplies one, is one path change here.

                 T-112 — larger from a laptop upwards, where the bar has the
                 room and the association asked for it. The phone keeps 48. --}}
            <x-brand.logo-plate variant="full" :height="48" :large-height="68" :href="route('home')" class="shrink-0" />

            {{-- T-447 — ten rows do not fit beside the logo below a laptop's
                 width, so the headings are drawn here from `lg` and the
                 scrolling strip carries them below it. Above `lg` a bar that
                 is still too long for its window wraps onto a second line
                 rather than pushing the page sideways. --}}
            <nav class="ms-auto flex min-w-0 flex-wrap items-center justify-end gap-1 text-sm" aria-label="{{ __('sanabel.public.main_nav') }}" data-testid="nav-bar">
                {{-- T-89 — the bar is rows the association edits, so adding a
                     link is an insert and not a release.

                     T-430 — and the row that leads to the sign-in page is the
                     account itself: a visitor reads its label and a signed-in
                     reader the «حسابي» menu, in the place the association gave
                     it. A highlighted row is the gold button, since the green
                     one is already «تبرع الآن».

                     T-447 — the account stays from `sm`, as T-327 put it; the
                     strip leaves its own copy out from there. --}}
                @foreach ($navLinks as $link)
                    @if ($link->opensAccount())
                        <span class="hidden sm:inline-flex"><x-account-menu :guest-label="$link->title_ar" /></span>
                    @elseif ($link->is_highlighted)
                        @php($here = request()->getPathInfo() === rtrim($link->link, '/'))
                        <a href="{{ $link->link }}"
                           class="btn-gold hidden shrink-0 whitespace-nowrap !px-3 text-sm no-underline lg:inline-flex"@if ($here) aria-current="page"@endif>{{ $link->title_ar }}</a>
                    @else
                        @php($here = request()->getPathInfo() === rtrim($link->link, '/') || ($link->link === '/' && request()->getPathInfo() === '/'))
                        <a
                            href="{{ $link->link }}"
                            @class([
                                'hidden shrink-0 whitespace-nowrap rounded-lg px-3 py-2 no-underline transition lg:block',
                                'font-semibold' => $here,
                            ])
                            style="color: {{ $here ? 'var(--accent)' : 'var(--text-muted)' }};"
                            @if ($here) aria-current="page" @endif
                        >{{ $link->title_ar }}</a>
                    @endif
                @endforeach

                {{-- T-147 — the basket says how many families are in it, the
                     way a shop's does. Signed-in donors only; it draws nothing
                     when the basket is empty. --}}
                @auth
                    <livewire:basket-count />
                @endauth

                {{-- T-327 — their approved bar ends with «تبرع الآن» and the
                     drawer button, in that order. The sticky button of T-103
                     stays for the long scroll; this one is for a reader who
                     has decided before scrolling at all. --}}
                @feature('general_donation')
                <a href="{{ route('donate.general') }}"
                   class="btn-primary inline-flex shrink-0 whitespace-nowrap !px-3 text-sm no-underline">
                    {{ __('sanabel.public.donate_now') }}
                </a>
                @endfeature

                {{-- T-327 — their approved bar on a telephone holds three
                     things only: the drawer, «تبرع الآن», and the logo. The
                     scheme switch and the account menu crowded it into two
                     lines, so from `sm` upwards they stay in the bar, and on
                     a telephone the switch moves into the drawer and the
                     account is reached from the bottom bar's «حسابي». --}}
                <span class="hidden sm:inline-flex"><x-theme-toggle /></span>

                {{-- T-430 — with the sign-in row hidden or deleted, a signed-in
                     reader still has the menu, and in it the way out (T-336).

                     T-447 — and a visitor still has the way in: the same
                     component draws «تسجيل دخول/حساب جديد» for a guest. --}}
                @unless ($navLinks->contains(fn ($link) => $link->opensAccount()))
                    <span class="hidden sm:inline-flex"><x-account-menu /></span>
                @endunless

                <button type="button" x-on:click="drawer = true"
                        class="btn-secondary inline-flex shrink-0 items-center !px-2.5"
                        :aria-expanded="drawer ? 'true' : 'false'"
                        aria-label="{{ __('sanabel.public.open_menu') }}">
                    <x-brand.icon name="menu" class="h-5 w-5" />
                </button>
            </nav>
        </div>

        {{-- T-327 — the drawer their page opens from «☰». Seven doors, the
             ones they listed, each to the page or the band that answers it.
             It is Alpine only: with no script the button simply does nothing
             and every one of these doors is still reachable from the bar, the
             foot of the page or the bands themselves. --}}
        {{-- T-471 — carried to the end of the page: the header's blur makes
             it the frame of anything fixed inside it, so the drawer was cut
             to the header's own height on every screen. --}}
        <template x-teleport="body">
        <div x-cloak x-show="drawer" class="fixed inset-0 z-50" role="dialog" aria-modal="true">
            <div x-show="drawer" x-transition.opacity class="absolute inset-0 bg-black/40"
                 x-on:click="drawer = false"></div>

            <nav
                x-show="drawer"
                x-transition:enter="transition duration-200" x-transition:enter-start="opacity-0"
                x-transition:leave="transition duration-150" x-transition:leave-end="opacity-0"
                class="absolute inset-y-0 end-0 flex w-80 max-w-[85vw] flex-col gap-1 overflow-y-auto p-4 shadow-xl"
                style="background-color: var(--card);"
                aria-label="{{ __('sanabel.public.open_menu') }}"
            >
                <div class="mb-2 flex items-center justify-between gap-2">
                    <button type="button" x-on:click="drawer = false"
                            class="btn-secondary !px-2.5"
                            aria-label="{{ __('sanabel.public.close_menu') }}">
                        <x-brand.icon name="x" class="h-5 w-5" />
                    </button>

                    {{-- The scheme switch a telephone cannot reach in the bar. --}}
                    <span class="sm:hidden"><x-theme-toggle /></span>
                </div>

                {{-- T-471 — below `lg` the association's own rows live here, not
                     on a strip that scrolls sideways under the logo, as they
                     asked on 15 December: «خلي القائمة على الجوال تكون ضمن
                     القائمة الجانبية». A visitor's sign-in row is left out,
                     since the foot of this drawer is the way in on a
                     telephone and the bar on a tablet. A computer still reads
                     the rows on the bar. --}}
                @php($drawerRows = $navLinks->reject(fn ($link) => $link->opensAccount() && ! auth()->check()))
                <div class="mb-2 flex flex-col gap-1 border-b pb-2 lg:hidden" style="border-color: var(--border);"
                     x-on:click="if ($event.target.closest('a')) drawer = false"
                     data-testid="drawer-nav">
                    @foreach ($drawerRows as $link)
                        @if ($link->opensAccount())
                            {{-- A signed-in reader's «حسابي», to their own page; a
                                 telephone only, since a tablet has the menu in the bar. --}}
                            <a href="{{ auth()->user()->hasRole('beneficiary') ? route('family.portal') : route('donor.portal') }}"
                               class="flex items-center rounded-lg py-3 pe-3 ps-11 no-underline sm:hidden"
                               style="color: var(--text);">{{ __('sanabel.public.my_account') }}</a>
                        @elseif ($link->is_highlighted)
                            @php($here = request()->getPathInfo() === rtrim((string) $link->link, '/'))
                            <a href="{{ $link->link }}"
                               class="btn-gold justify-center no-underline"@if ($here) aria-current="page"@endif>{{ $link->title_ar }}</a>
                        @else
                            @php($here = request()->getPathInfo() === rtrim((string) $link->link, '/'))
                            <a
                                href="{{ $link->link }}"
                                @class(['flex items-center rounded-lg py-3 pe-3 ps-11 no-underline', 'font-semibold' => $here])
                                style="color: {{ $here ? 'var(--accent)' : 'var(--text)' }};"
                                @if ($here) aria-current="page" @endif
                            >{{ $link->title_ar }}</a>
                        @endif
                    @endforeach
                </div>

                {{-- A door the rows above already carry is drawn once below `lg`. --}}
                @php($rowPaths = $drawerRows->reject(fn ($link) => $link->opensAccount())->map(fn ($link) => rtrim((string) $link->link, '/') ?: '/')->all())
                @foreach ([
                    ['home', url('/'), 'home'],
                    ['giving', url('/#zakat'), 'heart'],
                    ['health', url('/#health'), 'medical'],
                    ['about', url('/about'), 'info'],
                    ['governance', url('/internal-oversight'), 'scales'],
                    ['faq', url('/faq'), 'file-search'],
                    ['contact', url('/contact'), 'phone'],
                ] as [$key, $href, $icon])
                    @php($path = substr($href, strlen(url('/'))) ?: '/')
                    <a href="{{ $href }}" x-on:click="drawer = false"
                       @class(['items-center gap-3 rounded-lg px-3 py-3 no-underline', in_array(rtrim($path, '/') ?: '/', $rowPaths, true) ? 'hidden lg:flex' : 'flex'])
                       style="color: var(--text);">
                        <x-brand.icon :name="$icon" class="h-5 w-5" style="color: var(--accent);" />
                        {{ __('sanabel.public.menu.'.$key) }}
                    </a>
                @endforeach

                {{-- T-336 — the way out, on a telephone.

                     T-327 put the account menu behind `sm:` and said the
                     account is reached from the bottom bar's «حسابي». That
                     bar leads to the donor page, and the only button that
                     ends a session lives in the menu that was hidden: a
                     member of staff who signed in on a telephone had no way
                     to sign out of the public site at all, and no way in
                     either, because the «تسجيل الدخول» button is the other
                     half of the same hidden component.

                     So the two rows the bottom bar cannot carry are here,
                     and only below `sm`, where the bar has them already. --}}
                <div class="mt-2 border-t pt-2 sm:hidden" style="border-color: var(--border);"
                     data-testid="drawer-account">
                    @auth
                        <p class="px-3 pb-1 text-xs" style="color: var(--text-muted);">
                            {{ __('sanabel.public.my_account') }} — {{ auth()->user()->name }}
                        </p>

                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit"
                                    class="flex w-full items-center gap-3 rounded-lg px-3 py-3 text-start"
                                    style="color: var(--text);">
                                <x-brand.icon name="person" class="h-5 w-5" style="color: var(--accent);" />
                                {{ __('sanabel.public.logout_full') }}
                            </button>
                        </form>
                    @else
                        <a href="{{ route('login') }}" x-on:click="drawer = false"
                           class="flex items-center gap-3 rounded-lg px-3 py-3 no-underline"
                           style="color: var(--text);">
                            <x-brand.icon name="person" class="h-5 w-5" style="color: var(--accent);" />
                            {{ __('sanabel.public.login') }}
                        </a>
                    @endauth
                </div>
            </nav>
        </div>
        </template>
    </header>

    {{-- T-108 — room at the foot for the floating donate button, so it never
         comes to rest on top of the last card on the page. --}}
    <main id="main" class="mx-auto max-w-6xl px-4 pb-24 pt-8 sm:pb-8">
        @if (session('status'))
            <div class="alert-success mb-6" role="status">{{ session('status') }}</div>
        @endif

        {{-- T-485 — «آخر رابط صالح خلال 30 يومًا بموافقة التخزين». The visit
             remembers the link; the device keeps it only when the visitor
             says so, and the visitor may take it off. --}}
        @if (app(\App\Services\AmbassadorAttribution::class)->awaitsConsent())
            <div class="card mb-6 flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between" role="note">
                <p>{{ __('sanabel.ambassador_points.referral_notice', ['days' => \App\Services\AmbassadorAttribution::referralDays()]) }}</p>
                <div class="flex shrink-0 gap-2">
                    <form method="POST" action="{{ route('ambassador.consent') }}">
                        @csrf
                        <button type="submit" class="btn-primary text-xs">{{ __('sanabel.ambassador_points.referral_keep') }}</button>
                    </form>
                    <form method="POST" action="{{ route('ambassador.forget') }}">
                        @csrf
                        <button type="submit" class="btn-secondary text-xs">{{ __('sanabel.ambassador_points.referral_drop') }}</button>
                    </form>
                </div>
            </div>
        @endif

        @yield('content')
        {{ $slot ?? '' }}
    </main>

    {{-- T-327 — their approved page closes on a deep green band rather than a
         white one with a hairline over it. The lockup is the on-dark artwork,
         which is what that variant is for, and the links sit beside it instead
         of under it.

         T-408 — and the social circles their file draws are here now. They
         were held back because nothing in this system held the association's
         own accounts, and five icons leading nowhere are worse than none;
         the addresses are rows on the settings screen as of today, and a row
         they have not typed still draws nothing. --}}
    <footer id="footer" class="mt-16 scroll-mt-24" style="background-color: var(--brand-green-dark, #103a28); color: #eaf5ee;">
        <div class="mx-auto max-w-6xl px-4 py-10">
            <div class="flex flex-col items-start gap-6 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    {{-- The footer has the room the bar does not, so the lockup
                         is shown at a size where its own tagline can be read.
                         The line beneath it is therefore dropped: the artwork
                         already carries it. --}}
                    {{-- The band is deep green whichever scheme the reader
                         is on, so the on-dark artwork is named here rather
                         than left to the component's own light-and-dark
                         switch, which would draw the dark-ink lockup on it. --}}
                    <img src="{{ asset(config('brand.logo.on_dark.full')) }}"
                         alt="{{ __('sanabel.app_name') }}" height="120"
                         class="h-[120px] w-auto">

                </div>

                {{-- The footer the design asks for, as rows: how we work,
                     who we are, the privacy policy, the oversight committee,
                     the terms, the questions, and the financial transparency
                     page. Each is a link the association edits or removes. --}}
                <nav class="grid max-w-xl grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-2"
                     aria-label="{{ __('sanabel.public.footer_nav') }}">
                    @foreach ($footerLinks as $link)
                        <a href="{{ $link->link }}" class="no-underline" style="color: #cfe6d8;">{{ $link->title_ar }}</a>
                    @endforeach
                </nav>
            </div>

            {{-- T-408 — «نحتاج علامتهم وعند الضغط عليهم يذهب إلى هناك»,
                 12 December. Each circle is named for a reader who cannot see
                 it, opens in its own tab, and is drawn only for an account
                 that exists. --}}
            @if (! empty($socialLinks))
                <ul class="mt-8 flex flex-wrap items-center gap-3"
                    aria-label="{{ __('sanabel.social.heading') }}">
                    @foreach ($socialLinks as $social)
                        <li>
                            <a href="{{ $social['url'] }}" target="_blank" rel="noopener noreferrer"
                               class="flex h-10 w-10 items-center justify-center rounded-full no-underline transition"
                               style="background-color: rgba(255,255,255,0.1); color: #eaf5ee;"
                               title="{{ __('sanabel.social.'.$social['platform']) }}">
                                <x-brand.icon :name="$social['platform']" class="h-5 w-5" />
                                <span class="sr-only">{{ __('sanabel.social.'.$social['platform']) }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif

            <div class="rule-gold my-6"></div>

            {{-- T-408 — «حبيبنا نحتاج أضافة أسفل الصفحة: ترخيص سنابل الوفاء»,
                 12 December.

                 T-439 — and the sentence they then approved word for word.
                 It opens with the legal name, so the name is no longer a line
                 of its own above it. The name, the number and the date are
                 rows the association edits; the sentence that binds them is
                 one string. Each value is escaped and isolated in <bdi>, so a
                 number like «3100/ت/ر/ق» keeps its own reading order inside
                 the Arabic sentence and cannot reorder the words around it;
                 the number is also kept on one line, since a phone otherwise
                 broke it at a slash.

                 The sentence is drawn whenever there is a number to state. A
                 blank legal name is read as the brand name, and a blank date
                 drops only «بتاريخ …» from the sentence. With no number, the
                 name stands alone as it did before T-439. --}}
            @if ($licenceNo !== '')
                <p class="text-xs leading-relaxed" style="color: #cfe6d8;">
                    {!! __($licenceDate !== '' ? 'sanabel.public.licence_line' : 'sanabel.public.licence_line_undated', [
                        'name' => '<bdi>'.e($legalName !== '' ? $legalName : __('sanabel.app_name')).'</bdi>',
                        'licence' => '<bdi class="whitespace-nowrap">'.e($licenceNo).'</bdi>',
                        'date' => '<bdi>'.e($licenceDate).'</bdi>',
                    ]) !!}
                </p>
            @elseif ($legalName !== '')
                <p class="text-sm font-semibold" style="color: #eaf5ee;">{{ $legalName }}</p>
            @endif

            <p class="mt-3 text-xs" style="color: #b7d4c3;">
                {{ __('sanabel.app_name') }} — {{ __('sanabel.public.footer') }}
            </p>
        </div>
    </footer>

    {{--
        T-103 — the donate button that follows the page.

        Asked for on 15 October: «نحتاج سهم تبع الدفع المباشر يمشي معه في
        الشاشة لما يطلع في الشاشة أو ينزل».

        T-415 — and given its shape on 13 December, with a picture: «التبرع
        السريع يكون بهالشكل وليس على الواجهة مباشر بل انما زر متل floating
        button». A tab held to the screen's right edge, half way down, with
        its name and a plus. It replaces T-409, which had put the whole
        quick-donation form on the front page; the association wants the door,
        not the room.

        It used to wait until the visitor had scrolled 400 pixels, and it was
        hidden on telephones so as not to land on the bar of five at the foot
        of the screen. Half way down the edge it lands on nothing, so it is
        there from the first screen and on every size. Still a plain link: it
        works with no script at all, and it is not drawn on the page it leads
        to, where it would only reload what the visitor is reading.
    --}}
    @unless (request()->routeIs('donate.general'))
        @feature('general_donation')
            <a href="{{ route('donate.general') }}"
               data-quick-donate-tab
               class="fixed start-0 top-1/2 z-40 flex -translate-y-1/2 items-center gap-2 rounded-e-xl border border-s-0 py-1.5 pe-1.5 ps-3 text-sm font-semibold no-underline shadow-lg print:hidden"
               style="background-color: var(--card); color: var(--text); border-color: var(--border);">
                <span>{{ __('sanabel.public.donate_sticky') }}</span>
                <span class="flex h-8 w-8 items-center justify-center rounded-lg"
                      style="background-color: var(--brand-green-dark, #103a28); color: #ffffff;">
                    <x-brand.icon name="plus-circle" class="h-5 w-5" />
                </span>
            </a>
        @endfeature
    @endunless

    {{-- T-327 — the bar their page puts at the foot of a telephone: five
         doors a donor uses over and over, where a thumb reaches them. It is
         drawn on the phone only, which is why the sticky donate button above
         is now from `sm` upwards — the two were landing on one another.

         `pb-24` on <main> is what keeps the last card clear of it. --}}
    <nav class="fixed inset-x-0 bottom-0 z-40 border-t print:hidden sm:hidden"
         style="border-color: var(--border); background-color: var(--card);"
         aria-label="{{ __('sanabel.public.main_nav') }}">
        {{-- A household that signs in is here to read its own file, not to
             fill a basket (T-194). The bar follows the same rule the account
             menu already follows, so the two can never disagree. --}}
        @php($household = auth()->check() && auth()->user()->hasRole('beneficiary'))
        {{-- T-446 — a dot on the account's own tab while a notice is unread. --}}
        @php($unreadNotices = \App\Models\AppNotification::unreadCountFor(auth()->user()))

        <div @class(['grid', 'grid-cols-3' => $household, 'grid-cols-5' => ! $household])>
            @foreach ($household ? [
                ['file', route('family.portal'), 'person'],
                ['cases', route('cases.browse'), 'family'],
                ['contact', route('page', 'contact'), 'phone'],
            ] : [
                ['account', route('donor.portal'), 'person'],
                ['cases', route('cases.browse'), 'family'],
                ['basket', route('donor.basket'), 'card'],
                // T-355 — only while that door is open.
                ...(\App\Services\Features::enabled('gift')
                    ? [['gifts', route('gift.give'), 'gift']]
                    : []),
                ['favourites', route('donor.favourites'), 'heart'],
            ] as [$key, $href, $icon])
                <a href="{{ $href }}"
                   class="flex flex-col items-center gap-1 py-2 text-[11px] no-underline"
                   style="color: var(--text-muted);">
                    <span class="relative">
                        <x-brand.icon :name="$icon" class="h-5 w-5" />
                        @if ($unreadNotices && in_array($key, ['account', 'file'], true))
                            <span class="absolute -end-1 -top-0.5 h-2 w-2 rounded-full bg-red-600"
                                  data-testid="tab-unread-dot"></span>
                            <span class="sr-only">{{ __('sanabel.inbox.has_unread') }}</span>
                        @endif
                    </span>
                    {{ __('sanabel.public.tabbar.'.$key) }}
                </a>
            @endforeach
        </div>
    </nav>

    @livewireScripts
</body>
</html>
