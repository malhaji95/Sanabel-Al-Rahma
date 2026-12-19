@props(['complaints'])

{{--
    T-497 — «شكاواي»: «يجب أن تظهر وتبقى لديه في حسابه من أجل مراجعة
    الشكوى», 19 December. What the reporter filed while signed in, read back
    through ComplaintService::publicView only: the reference, the subject
    they wrote, the status and the day it last moved (T-499:
    status_changed_at, not updated_at). No note, no owner, nobody it
    is about. Read-only; an appeal is made on the contact desk.
--}}
<section id="my-complaints" class="mt-10">
    <h2 class="text-lg font-bold">{{ __('sanabel.complaint.mine') }}</h2>

    @if ($complaints->isEmpty())
        <p class="mt-2 text-sm" style="color: var(--text-muted);">{{ __('sanabel.complaint.mine_empty') }}</p>
    @else
        <ul class="mt-3 space-y-3">
            @foreach ($complaints as $complaint)
                <li class="card text-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="tabular font-bold" dir="ltr">{{ $complaint['reference_no'] }}</span>
                        <span class="badge">{{ $complaint['status_label'] }}</span>
                    </div>
                    <p class="mt-1">{{ $complaint['subject_ar'] }}</p>
                    <p class="tabular mt-1 text-xs" style="color: var(--text-muted);">
                        {{ __('sanabel.complaint.created_at') }}: {{ $complaint['created_at']?->format('Y-m-d') }}
                        · {{ __('sanabel.complaint.updated_at') }}: {{ $complaint['status_changed_at']?->format('Y-m-d') }}
                    </p>
                </li>
            @endforeach
        </ul>
    @endif

    <p class="mt-3 text-xs leading-relaxed" style="color: var(--text-muted);">
        {{ __('sanabel.contact.track_scope') }}
        <a href="{{ route('contact') }}" style="color: var(--accent);">{{ __('sanabel.contact.door_track') }}</a>
    </p>
</section>
