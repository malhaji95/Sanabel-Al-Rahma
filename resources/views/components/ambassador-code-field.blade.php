{{-- T-485 — the ambassador's code, typed. Optional; it wins over any link. --}}
@props(['id' => 'ambassador-code'])
<div>
    <label class="field-label" for="{{ $id }}">{{ __('sanabel.ambassador_points.code_field') }}</label>
    <input id="{{ $id }}" type="text" dir="ltr" maxlength="32" autocomplete="off"
           wire:model="ambassadorCode" class="field tabular uppercase">
    <p class="mt-1 text-xs" style="color: var(--text-muted);">{{ __('sanabel.ambassador_points.code_help') }}</p>
    @error('ambassadorCode')
        <p class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
    @enderror
</div>
