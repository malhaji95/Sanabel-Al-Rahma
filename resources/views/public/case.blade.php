@extends('layouts.app')

@section('title', $card ? __('sanabel.public.case_title', ['file' => $card['file_number']]) : __('sanabel.share.closed_title'))

{{-- What a shared link shows before anyone opens it. Deliberately general: the
     kind of help and the area, never a household's own particulars. --}}
@section('share_title', $card
    ? __('sanabel.share.case_title', ['need' => $card['need_type_label'], 'area' => $card['area_ar']])
    : __('sanabel.share.closed_title'))
@section('share_description', __('sanabel.share.case_description'))

@section('content')
    @if ($closed)
        <div class="card mx-auto max-w-2xl text-center">
            <h1 class="text-xl">{{ __('sanabel.share.closed_title') }}</h1>
            <p class="mt-3" style="color: var(--text-muted);">{{ __('sanabel.share.closed_body') }}</p>
            <a href="{{ route('cases.browse') }}" class="btn-primary mt-5 inline-block no-underline">
                {{ __('sanabel.share.browse_others') }}
            </a>
        </div>

        @if ($alternatives->isNotEmpty())
            <h2 class="mb-4 mt-10 text-lg">{{ __('sanabel.share.other_cases') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($alternatives as $other)
                    <x-masked-case-card :case="$other" />
                @endforeach
            </div>
        @endif
    @else
        <div class="mx-auto max-w-2xl">
            <x-masked-case-card :case="$card" />

            {{-- T-101 — the household itself, on the family's own page. It is
                 not on the grid card: a dozen fields and a roster per card
                 would bury the one thing the grid is for, which is choosing. --}}
            <x-case-household :case="$card" />

            {{--
                T-370 — the family goes with the donor.

                «تأكد انه التبرع حسب الملفات او العائلات بنفس الشكل بحيث يمكن
                تتبعه ولا يذهب لتبرع عام», 5 December. This button pointed at
                the basket without putting the family in it, so a donor who
                followed a shared link about one household reached an empty
                basket — and anything they gave from there was general money.

                Three readers, as on a campaign's card: a donor gets the
                giving box that earmarks the money; anybody else gets the
                donation page with this file in the address, so verification
                allocates it here; and a household's own account gets neither
                (T-220 — «حساب عيلة وبدها تتبرع؟ هاد الخيار مرفوض»).
            --}}
            @if (auth()->user()?->isFamily())
                {{-- Nothing. The refusal is in AddToBasket as well. --}}
            @elseif (auth()->user()?->givesAsThemselves())
                <div class="card mt-5">
                    <livewire:add-to-basket
                        :file-number="$card['file_number']"
                        :remaining="$card['remaining_amount']"
                        :target-remaining="$card['target_remaining'] ?? 0"
                        :coverage-month="$card['coverage_month'] ?? null"
                        :key="'case-basket-' . $card['file_number'] . '-' . ($card['coverage_month'] ?? '')"
                    />
                </div>
            @else
                <div class="mt-5 space-y-2">
                    @feature('general_donation')
                    <a href="{{ route('donate.general', ['case' => $card['file_number']]) }}"
                       class="btn-primary block text-center no-underline">
                        {{ __('sanabel.public.donate_now') }}
                    </a>
                    @endfeature

                    {{-- T-369 — a line that is true for whoever reads it. --}}
                    <p class="text-center text-xs" style="color: var(--text-muted);">
                        @auth
                            {{ __('sanabel.public.donation_is_tracked_family') }}
                        @else
                            <a href="{{ route('login') }}" style="color: var(--accent);">
                                {{ __('sanabel.public.login') }}
                            </a>
                            {{ __('sanabel.public.earmark_needs_account') }}
                        @endauth
                    </p>
                </div>
            @endif

            <div class="mt-5 flex flex-wrap items-center gap-3">
                {{-- T-180 — and the way to keep this family, on the page a
                     shared link lands on. Drawn for a signed-in donor only;
                     the component decides that for itself. --}}
                <livewire:favourite-toggle :file-number="$card['file_number']" />

                @if ($card['can_share'] ?? true)
                    <x-share-button
                        :url="route('opportunity', $card['file_number'])"
                        :title="__('sanabel.share.case_title', ['need' => $card['need_type_label'], 'area' => $card['area_ar']])" />
                @endif
            </div>
        </div>
    @endif
@endsection
