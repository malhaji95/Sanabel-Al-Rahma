{{--
    T-335 — «قاعدة عامة عند وجود اي خطأ بالمعلومات المدخلة من أي فورم يجب
    اظهار رسالة خطأ واضحة مع سبب الخطأ», 2 December.

    Every form here already painted its own fields red and said why under each
    one. What it did not do was say anything a person could see: the gift page
    is three screens long, and a refusal about the recipient's number on the
    second card was written in a place nobody was looking. The form simply did
    not submit, and a form that does nothing and says nothing reads as broken.

    So the reasons are gathered at the top of the form and scrolled to. The
    sentences are Laravel's own, which already name the field in Arabic from
    the `attributes` each component passes — nothing here rewords them, so a
    reason said here and a reason said under the box are the same reason.
--}}

@if ($errors->any())
    <div
        class="alert-danger mt-4 flex-col !items-stretch"
        role="alert"
        aria-live="assertive"
        x-data
        x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'center' }))"
        wire:key="form-errors-{{ $errors->count() }}"
    >
        <p class="font-medium">
            {{ trans_choice('sanabel.forms.errors_heading', $errors->count(), ['count' => $errors->count()]) }}
        </p>

        <ul class="mt-2 list-inside list-disc space-y-1 text-sm">
            @foreach ($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
@endif
