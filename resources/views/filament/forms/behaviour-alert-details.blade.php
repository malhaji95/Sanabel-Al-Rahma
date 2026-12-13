{{--
    T-437 — what an unusual-behaviour alert counted, read from the audit log
    as it stands now. Read-only. The number searched for is never shown: it
    was never written down (rule 10).
--}}
<div dir="rtl" style="font-size: 0.875rem; line-height: 1.6;">
    @if ($rows === [])
        <div style="opacity: 0.7;">{{ __('sanabel.unusual.details_empty') }}</div>
    @else
        <table style="width: 100%; border-collapse: collapse;">
            <tbody>
                @foreach ($rows as $row)
                    <tr style="border-bottom: 1px solid rgba(128, 128, 128, 0.2);">
                        <td style="padding: 0.25rem 0.5rem; white-space: nowrap;">{{ $row['at'] }}</td>
                        <td style="padding: 0.25rem 0.5rem;">{{ $row['result'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
