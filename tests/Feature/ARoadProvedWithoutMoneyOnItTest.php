<?php

use App\Models\Donation;
use App\Models\Donor;
use App\Models\PaymentBill;
use App\Payments\ShamCash\Jwe;
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\PlatformStats;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 | T-391 — «اريد فقط اختبار ان التبرع يتم عبر الربط مع شام كاش بشكل اختباري
 | حالياً دون أثر في القيم والنظام», ٩ ديسمبر.
 |
 | والطلبُ شرطانِ لا واحد، وهما يتجاذبان: أن يُمَرَّ على الطريقِ كلِّه — فاتورةٌ
 | تُفتَحُ ودفعٌ يقعُ وإشعارٌ يعود — وألّا يتحرّكَ رقمٌ واحدٌ في النظام. فما
 | يُحرّكُ الأرقامَ هو التبرع، لا الفاتورة؛ فالفاتورةُ هنا بلا تبرعٍ خلفَها.
 |
 | وما يُحرَسُ أدناه هو الشرطُ الثاني بالذات: لا صفَّ في سجلِّ المال، ولا رقمَ
 | على الصفحةِ الرئيسية، ولا مطالبةَ في طابورِ أمينِ الصندوق — حتى بعدَ أن
 | يصلَ الإشعارُ ويقولَ «مدفوعة».
 */

beforeEach(function () {
    seedCore();
    regionWithRates();

    $this->secret = base64_encode(str_repeat('k', 32));

    config()->set('sanabel.shamcash', [
        'base_url' => 'https://dev.example.test/services',
        'agent_key' => 'agent-of-the-test',
        'secret_key' => $this->secret,
    ]);

    Cache::forget('platform.stats');
});

function probeBill(): PaymentBill
{
    Http::fake(['*createBill' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/probe']])]);

    return app(ShamCashPayment::class)->probe(
        50000,
        'https://us.test/shamcash/callback',
        'https://us.test/pay/shamcash/return',
    );
}

it('opens a bill at shamcash with no donation behind it', function () {
    $bill = probeBill();

    expect($bill->isProbe())->toBeTrue()
        ->and($bill->payment_url)->toBe('https://pay.test/probe')
        ->and($bill->status)->toBe(PaymentBill::PENDING)
        ->and(Donation::count())->toBe(0);
});

it('leaves every figure where it was, even once the notice says paid', function () {
    $bill = probeBill();

    $this->postJson('/shamcash/callback', [
        'encData' => (new Jwe($this->secret))->seal([
            'billNo' => $bill->bill_no,
            'tranId' => 3580921,
            'statusId' => 4,
        ]),
    ])->assertOk();

    Cache::forget('platform.stats');
    $stats = app(PlatformStats::class)->all();

    expect($bill->refresh()->status)->toBe(PaymentBill::PAID)
        ->and($bill->tran_id)->toBe(3580921)
        // ولا شيءَ غيرَ ذلك تحرّك.
        ->and(Donation::count())->toBe(0)
        ->and(Donor::count())->toBe(0)
        ->and($stats['donated'])->toBe(0)
        ->and($stats['donations'])->toBe(0);
});

it('expires without leaving a claim behind, because there was none', function () {
    $bill = probeBill();

    app(ShamCashPayment::class)->settle($bill->bill_no, 3, null);

    expect($bill->refresh()->status)->toBe(PaymentBill::EXPIRED)
        ->and(Donation::count())->toBe(0);
});

it('closes the bill where shamcash refused to open it', function () {
    Http::fake(['*createBill' => Http::response(['result' => 1700, 'message' => 'EPay Custom Error'])]);

    $bill = app(ShamCashPayment::class)->probe(
        50000,
        'https://us.test/shamcash/callback',
        'https://us.test/pay/shamcash/return',
    );

    expect($bill->status)->toBe(PaymentBill::FAILED)
        ->and(Donation::count())->toBe(0);
});

it('carries a bill number of its own, so a probe is never read as a donation', function () {
    expect(probeBill()->bill_no)->toStartWith('SWA-PROBE-');
});

it('asks the command for the road and gets a link to walk it', function () {
    Http::fake(['*createBill' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/probe']])]);

    $this->artisan('sanabel:shamcash-probe --amount=50000 --wait=0')
        ->expectsOutputToContain('https://pay.test/probe')
        ->expectsOutputToContain('500.00');

    expect(Donation::count())->toBe(0)
        ->and(PaymentBill::firstOrFail()->isProbe())->toBeTrue();
});

it('refuses an amount that is not money', function () {
    Http::fake();

    $this->artisan('sanabel:shamcash-probe --amount=0')->assertFailed();

    expect(PaymentBill::count())->toBe(0);
});
