{{--
    T-434 — «فائضة الحملة لا يرد. يرد مبلغ الخطأ. او عند الغاء. ويتحمل
    المتبرع رسوم إعادة المبلغ. ويبقى بالصندوق العام ألا اذا طلب المتبرع رده.»

    The platform's own policy, read before the transfer, beside whatever a
    campaign says of itself. The days are the association's setting.
--}}
<div {{ $attributes->merge(['class' => 'text-sm']) }}>
    <p class="font-medium">{{ __('sanabel.refund_policy.title') }}</p>
    <p class="mt-1 leading-relaxed" style="color: var(--text-muted);">
        {{ __('sanabel.refund_policy.body', ['days' => \App\Services\DonationRefundService::requestDays()]) }}
    </p>
</div>
