<?php

use App\Models\Donor;
use App\Models\PaymentBill;
use App\Models\Setting;
use App\Payments\ShamCash\Jwe;
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\Features;
use Illuminate\Support\Facades\Http;

/*
 | T-385 — الخبرُ الآتي من شام كاش، والسؤالُ حينَ لا يأتي.
 |
 | هذا هو الطرفُ الوحيدُ الذي ينادينا فيه غيرُنا، فما يُحرَسُ هنا هو أنّ هويّةَ
 | المُنادي ختمُ حمولتِه لا عنوانُه ولا جلسة، وأنّ بابَ الخبرِ يبقى مفتوحاً وإن
 | أُغلِقَ بابُ الدفع — إغلاقُ بابٍ أمامَ متبرعٍ جديدٍ شيء، وقطعُ خبرِ فاتورةٍ
 | خرجتْ قبلَ الإغلاقِ شيءٌ آخر.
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

    $this->donor = Donor::factory()->create(['user_id' => userWithRole('donor')->id]);
});

/*
 | طرفانِ لا طرف. أوّلُ قالبٍ مُطابقٍ هو الذي يُجيب، فقالبٌ بنجمةٍ واحدةٍ
 | يُجيبُ عن «createBill» و«getBillInfo» معاً — ويجعلُ اختبارَ التسويةِ يقرأُ
 | ردَّ فتحِ الفاتورةِ ويظنُّه جواباً عن سؤالِه. فكلُّ طرفٍ بعنوانِه.
 */
function fakeShamCash(array $info = ['result' => 2500, 'data' => []]): void
{
    Http::fake([
        '*createBill' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/x']]),
        '*getBillInfo' => Http::response($info),
    ]);
}

function billWaiting(array $info = ['result' => 2500, 'data' => []]): PaymentBill
{
    fakeShamCash($info);

    return app(ShamCashPayment::class)->start(
        ['donor_id' => test()->donor->id, 'amount' => 50000],
        'https://us.test/shamcash/callback',
        'https://us.test/pay/shamcash/return',
    );
}

function knock(array $payload, ?string $secret = null): Illuminate\Testing\TestResponse
{
    return test()->postJson('/shamcash/callback', [
        'encData' => (new Jwe($secret ?? test()->secret))->seal($payload),
    ]);
}

it('verifies the donation on a sealed notice saying the bill was paid', function () {
    $bill = billWaiting();

    knock(['billNo' => $bill->bill_no, 'tranId' => 3580921, 'statusId' => 4])
        ->assertOk()
        ->assertJson(['received' => true]);

    expect($bill->refresh()->status)->toBe(PaymentBill::PAID)
        ->and($bill->tran_id)->toBe(3580921)
        ->and($bill->donation->refresh()->status)->toBe('verified');
});

it('closes a bill nobody paid, and the claim behind it with it', function () {
    $bill = billWaiting();

    knock(['billNo' => $bill->bill_no, 'tranId' => null, 'statusId' => 3])->assertOk();

    expect($bill->refresh()->status)->toBe(PaymentBill::EXPIRED)
        ->and($bill->donation->refresh()->status)->toBe('rejected');
});

it('refuses a notice sealed with somebody else key, and moves no money', function () {
    $bill = billWaiting();

    knock(['billNo' => $bill->bill_no, 'tranId' => 1, 'statusId' => 4], base64_encode(str_repeat('x', 32)))
        ->assertStatus(400);

    expect($bill->refresh()->status)->toBe(PaymentBill::PENDING)
        ->and($bill->donation->refresh()->status)->toBe('pending');
});

it('refuses a notice that was not sealed at all', function () {
    $bill = billWaiting();

    $this->postJson('/shamcash/callback', [
        'encData' => json_encode(['billNo' => $bill->bill_no, 'statusId' => 4]),
    ])->assertStatus(400);

    expect($bill->refresh()->status)->toBe(PaymentBill::PENDING);
});

it('refuses a notice whose hour has passed, which is what stops a replay', function () {
    $bill = billWaiting();

    $sealed = (new Jwe($this->secret))->seal(
        ['billNo' => $bill->bill_no, 'tranId' => 1, 'statusId' => 4],
        now()->subHour()->timestamp,
    );

    $this->postJson('/shamcash/callback', ['encData' => $sealed])->assertStatus(400);

    expect($bill->refresh()->status)->toBe(PaymentBill::PENDING);
});

it('says it received a bill number it never opened, so the news stops coming', function () {
    knock(['billNo' => 'SWA-NOTHINGHERE', 'tranId' => 1, 'statusId' => 4])
        ->assertOk()
        ->assertJson(['received' => true]);
});

it('keeps the door open for a bill that left before the association shut the gate', function () {
    $bill = billWaiting();

    Setting::put(Features::key('shamcash'), false);
    Setting::forgetLoaded();

    knock(['billNo' => $bill->bill_no, 'tranId' => 3580921, 'statusId' => 4])->assertOk();

    expect($bill->refresh()->status)->toBe(PaymentBill::PAID);
});

it('asks about a bill whose notice never came, once its quarter hour has passed', function () {
    $bill = billWaiting(['result' => 2500, 'data' => ['statusId' => 4, 'tranId' => 3827711]]);
    $bill->forceFill(['created_at' => now()->subMinutes(20)])->save();

    $this->artisan('sanabel:shamcash-reconcile')->assertSuccessful();

    expect($bill->refresh()->status)->toBe(PaymentBill::PAID)
        ->and($bill->tran_id)->toBe(3827711)
        ->and($bill->donation->refresh()->status)->toBe('verified');
});

it('leaves a bill alone while it is still young enough to be paid', function () {
    $bill = billWaiting(['result' => 2500, 'data' => ['statusId' => 4, 'tranId' => 1]]);

    $this->artisan('sanabel:shamcash-reconcile')->assertSuccessful();

    expect($bill->refresh()->status)->toBe(PaymentBill::PENDING)
        ->and($bill->reconcile_attempts)->toBe(0);
});

it('closes a bill shamcash never received, because no money can have moved under it', function () {
    $bill = billWaiting(['result' => 1703, 'message' => 'Bill Not Found']);
    $bill->forceFill(['created_at' => now()->subMinutes(20)])->save();

    $this->artisan('sanabel:shamcash-reconcile')->assertSuccessful();

    expect($bill->refresh()->status)->toBe(PaymentBill::EXPIRED)
        ->and($bill->donation->refresh()->status)->toBe('rejected');
});

it('leaves a bill waiting where it is still pending at their end', function () {
    $bill = billWaiting(['result' => 2500, 'data' => ['statusId' => 1, 'tranId' => null]]);
    $bill->forceFill(['created_at' => now()->subMinutes(20)])->save();

    $this->artisan('sanabel:shamcash-reconcile')->assertSuccessful();

    expect($bill->refresh()->status)->toBe(PaymentBill::PENDING)
        ->and($bill->reconcile_attempts)->toBe(1);
});

it('stops asking after three, rather than call a paid bill expired on a silence of ours', function () {
    $bill = billWaiting();
    $bill->forceFill(['created_at' => now()->subMinutes(20)])->save();

    // سؤالٌ لا يعودُ بجواب: الخادمُ ساقطٌ وكلُّ محاولةٍ تنتهي بلا شيء.
    Http::fake(['*getBillInfo' => Http::response('<html>down</html>', 502)]);

    foreach (range(1, 5) as $ignored) {
        $this->artisan('sanabel:shamcash-reconcile')->assertSuccessful();
    }

    expect($bill->refresh()->reconcile_attempts)->toBe(3)
        ->and($bill->status)->toBe(PaymentBill::PENDING);
});
