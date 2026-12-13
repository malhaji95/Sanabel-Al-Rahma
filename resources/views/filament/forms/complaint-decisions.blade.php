{{--
    T-427 — «كل قرار واستئناف موثق».

    Every answer given on this ticket and every appeal against one, oldest
    first, read from the audit log through Complaint::decisionHistory(). It
    reads; nothing on this page writes. An appeal is shown as the reporter's
    and never by the account that pressed it.

    Colours are written out rather than taken from classes, as in the views
    beside it: a utility Filament's build never saw draws nothing.
--}}
@php
    $record = $getRecord();
    $entries = $record ? $record->decisionHistory() : collect();
@endphp

<div dir="rtl" style="display:flex; flex-direction:column; gap:0;">
    @forelse ($entries as $entry)
        @php $colour = $entry['kind'] === 'appeal' ? '#a16207' : '#0e7490'; @endphp

        <div style="display:flex; gap:0.75rem; align-items:flex-start; padding:0.6rem 0; border-bottom:1px solid rgb(148 163 184 / 0.25);">
            <span style="flex:none; width:0.6rem; height:0.6rem; margin-top:0.45rem; border-radius:9999px; background-color:{{ $colour }};"></span>

            <div style="flex:1 1 auto; min-width:0;">
                <div style="font-weight:600; color:{{ $colour }};">
                    {{ $entry['kind'] === 'appeal' ? __('sanabel.complaint.appeal_entry') : __('sanabel.complaint.decision') }}
                    @if ($entry['status'])
                        — {{ __('sanabel.complaint_status.'.$entry['status']) }}
                    @endif
                </div>

                @if (filled($entry['text']))
                    <div style="font-size:0.875rem; opacity:0.85; white-space:pre-line;">{{ $entry['text'] === '[redacted]' ? __('sanabel.complaint.text_redacted') : $entry['text'] }}</div>
                @endif

                <div style="font-size:0.8125rem; opacity:0.7;">
                    {{ __('sanabel.timeline.by', ['name' => $entry['actor']
                        ?? ($entry['kind'] === 'appeal' ? __('sanabel.complaint.by_reporter') : __('sanabel.audit.system'))]) }}
                </div>
            </div>

            <div style="flex:none; font-size:0.8125rem; opacity:0.7; white-space:nowrap;">
                {{ $entry['at']?->format('Y-m-d H:i') }}
            </div>
        </div>
    @empty
        <div style="font-size:0.875rem; opacity:0.7;">{{ __('sanabel.complaint.no_decisions') }}</div>
    @endforelse
</div>
