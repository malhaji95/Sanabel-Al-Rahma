{{--
    T-414 — why an account's lists are empty.

    An account limited to a region with no region chosen now sees no family at
    all; before, it saw every family in the governorate. An empty list with no
    reason is the silence the association asked never to see again (T-413), so
    while the account has no place, every panel screen says so and says who can
    fix it. Inline colours for the reason T-179 gives: this is rendered inside
    Filament's stylesheet, where a class the panel's build never saw draws
    nothing.
--}}
@if (\App\Models\Scopes\RegionScope::unplaced(auth()->user()))
    <div
        role="alert"
        dir="rtl"
        class="flex flex-wrap items-center justify-center gap-x-2 gap-y-1 px-4 py-2 text-center text-sm font-medium"
        style="background-color: #92400E; color: #FFFFFF; position: sticky; top: 0; z-index: 40;"
    >
        <span>{{ __('sanabel.region.unassigned_title') }}</span>

        <span class="font-normal opacity-90">{{ __('sanabel.region.unassigned_body') }}</span>
    </div>
@endif
