@props(['extras', 'id' => 'extras', 'shamCash' => false])
{{--
    T-498 — «تحمّل أجور الدفع والتحويل» and «سهم في استدامة الخير», 19 December.

    Two independent boxes, both unticked when the page opens; the share's
    amounts appear only once its box is ticked, and no percentage is drawn.
    Under them, before the donor confirms, what they will pay line by line
    and the total to transfer. Nothing is drawn while both are switched off.
--}}
@if ($extras['fee_offered'] || $extras['sustain_offered'])
    <div class="space-y-4 rounded-xl border p-4" style="border-color: var(--border);">
        @if ($extras['fee_offered'])
            <label class="flex items-start gap-3 text-sm" for="{{ $id }}-fee">
                <input id="{{ $id }}-fee" type="checkbox" wire:model.live="coverFees" class="mt-1">
                <span>
                    <span class="font-medium">{{ $extras['texts']['fee_title'] }}</span>
                    <span class="mt-0.5 block text-xs leading-relaxed" style="color: var(--text-muted);">{{ $extras['texts']['fee_help'] }}</span>
                </span>
            </label>
            @error('coverFees')
                <p class="mt-1.5 ps-7 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        @endif

        @if ($extras['sustain_offered'])
            <div>
                <label class="flex items-start gap-3 text-sm" for="{{ $id }}-sustain">
                    <input id="{{ $id }}-sustain" type="checkbox" wire:model.live="addSustain" class="mt-1">
                    <span>
                        <span class="font-medium">{{ $extras['texts']['sustain_title'] }}</span>
                        <span class="mt-0.5 block text-xs leading-relaxed" style="color: var(--text-muted);">{{ $extras['texts']['sustain_help'] }}</span>
                    </span>
                </label>

                @if ($extras['adding_sustain'])
                    <div class="mt-3 flex flex-wrap gap-2 ps-7">
                        @foreach ($extras['amounts'] as $suggested)
                            <label class="flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-sm tabular" style="border-color: var(--border);">
                                <input type="radio" name="{{ $id }}-sustain-pick" value="{{ $suggested }}" wire:model.live="sustainPick">
                                {{ number_format($suggested) }}
                            </label>
                        @endforeach

                        @if ($extras['free'])
                            <label class="flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-sm" style="border-color: var(--border);">
                                <input type="radio" name="{{ $id }}-sustain-pick" value="other" wire:model.live="sustainPick">
                                {{ __('sanabel.extras.sustain_other') }}
                            </label>
                        @endif
                    </div>

                    @if ($extras['free'] && $extras['pick'] === 'other')
                        <div class="mt-3 ps-7">
                            <label class="field-label" for="{{ $id }}-sustain-other">{{ __('sanabel.extras.sustain_other_amount') }}</label>
                            <input id="{{ $id }}-sustain-other" type="number" min="1" dir="ltr"
                                   wire:model.live.debounce.400ms="sustainOther" class="field tabular">
                        </div>
                    @endif

                    @error('sustainOther')
                        <p class="mt-1.5 ps-7 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                @endif
            </div>
        @endif

        @if ($extras['base'] > 0)
            <div class="rounded-xl p-3 text-sm" style="background: var(--page);">
                <p class="font-medium">{{ __('sanabel.extras.breakdown') }}</p>
                <dl class="mt-2 space-y-1 tabular">
                    <div class="flex justify-between gap-3">
                        <dt>{{ __('sanabel.extras.donation') }}</dt>
                        <dd>{{ number_format($extras['base']) }}</dd>
                    </div>
                    @if ($extras['fee'] > 0)
                        <div class="flex justify-between gap-3">
                            <dt>{{ __('sanabel.extras.fee') }}</dt>
                            <dd>{{ number_format($extras['fee']) }}</dd>
                        </div>
                    @endif
                    @if ($extras['sustain'] > 0)
                        <div class="flex justify-between gap-3">
                            <dt>{{ __('sanabel.extras.sustain') }}</dt>
                            <dd>{{ number_format($extras['sustain']) }}</dd>
                        </div>
                    @endif
                    <div class="flex justify-between gap-3 border-t pt-1 font-bold" style="border-color: var(--border);">
                        <dt>{{ __('sanabel.extras.total') }}</dt>
                        <dd>{{ number_format($extras['total']) }} <span class="text-xs font-normal" style="color: var(--text-muted);">{{ \App\Services\Money::label() }}</span></dd>
                    </div>
                </dl>
                {{-- Where شام كاش is offered beside the transfer there is no
                     reference to type on its path, so the line names both. --}}
                <p class="mt-2 text-xs" style="color: var(--text-muted);">{{ $shamCash ? __('sanabel.extras.total_help_either') : __('sanabel.extras.total_help') }}</p>
            </div>
        @endif
    </div>
@endif
