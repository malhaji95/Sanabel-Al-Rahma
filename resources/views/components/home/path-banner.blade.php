{{--
    T-495 — a wide band of the home page in the health path's shape: a
    heading, a line, the picture the page's full width, and the buttons under
    it. Two bands use it: «المسار التطوعي» (T-494) and «أطلق حملتك».

    Every word, the picture and the link are the content manager's row; the
    page decides whether the band is drawn at all (it waits for the picture).
    Buttons of the band's own go in the slot, ahead of the one that leads to
    the band's link.
--}}
@props(['card', 'anchor', 'link', 'more'])

<section id="{{ $anchor }}" class="mt-10 scroll-mt-24" data-testid="{{ $anchor }}-banner">
    <h2 class="text-xl">{{ $card->title_ar }}</h2>

    @if ($card->body_ar)
        <p class="mb-4 mt-1 text-sm" style="color: var(--text-muted);">{{ $card->body_ar }}</p>
    @endif

    <a href="{{ $link }}" class="mt-4 block no-underline">
        <img src="{{ $card->imageUrl() }}"
             alt="{{ $card->title_ar }}"
             class="w-full rounded-2xl" loading="lazy" decoding="async">
    </a>

    <div class="mt-4 flex flex-wrap items-center justify-center gap-3">
        {{ $slot }}
        <a href="{{ $link }}" class="btn-secondary no-underline">
            {{ $more }}
        </a>
    </div>
</section>
