<?php

use App\Filament\Pages\ManageSettings;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\PaymentBill;
use App\Models\Setting;
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\Features;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/*
 | T-384 — الفاتورةُ التي تفتحُها شام كاش، ومن يراها أصلاً.
 |
 | شيئانِ يُحرَسانِ هنا قبلَ أن يُمَسَّ مالُ أحد. الأوّلُ أنّ البابَ ضيّقٌ عن
 | قصد: بوابةٌ مغلقةٌ وقائمةُ حساباتٍ فوقَها، حتى نُجرّبَ على خادمٍ حيٍّ دونَ
 | أن يرى متبرعٌ حقيقيٌّ زرّاً لم نطمئنَّ إليه. والثاني أنّ الخبرَ الواحدَ
 | يُقيَّدُ مرّةً واحدة: وثيقةُ شام كاش تقولُ إنّهم قد يُعيدونَ الإشعار، وإعادةُ
 | القيدِ هي أن يُخصَّمَ المالُ مرّتينِ من حيثُ لا يرى أحد.
 */

beforeEach(function () {
    seedCore();
    regionWithRates();

    config()->set('sanabel.shamcash', [
        'base_url' => 'https://dev.example.test/services',
        'agent_key' => 'agent-of-the-test',
        'secret_key' => base64_encode(str_repeat('k', 32)),
    ]);

    $this->user = userWithRole('donor');
    $this->donor = Donor::factory()->create(['user_id' => $this->user->id]);
});

function openShamCashDoor(): void
{
    Setting::put(Features::key('shamcash'), true);
    Setting::forgetLoaded();
}

function startABill(array $extra = []): PaymentBill
{
    return app(ShamCashPayment::class)->start(
        ['donor_id' => test()->donor->id, 'amount' => 50000] + $extra,
        'https://us.test/shamcash/callback',
        'https://us.test/pay/shamcash/return',
    );
}

it('shows the button to nobody while the door is shut', function () {
    Setting::put(ShamCashPayment::TESTERS, [$this->user->id]);
    Setting::forgetLoaded();

    expect(ShamCashPayment::openTo($this->user))->toBeFalse();
});

it('shows it to everybody once the door is open and no names are listed', function () {
    openShamCashDoor();

    expect(ShamCashPayment::openTo($this->user))->toBeTrue();
});

it('shows it only to the accounts named, while any are', function () {
    openShamCashDoor();

    $other = Donor::factory()->create(['user_id' => userWithRole('donor')->id]);

    Setting::put(ShamCashPayment::TESTERS, [$this->user->id]);
    Setting::forgetLoaded();

    expect(ShamCashPayment::openTo($this->user))->toBeTrue()
        ->and(ShamCashPayment::openTo($other->user))->toBeFalse()
        ->and(ShamCashPayment::openTo(null))->toBeFalse();
});

it('records the donation pending, under the bill number as its reference', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/abc']])]);

    $bill = startABill();

    expect($bill->status)->toBe(PaymentBill::PENDING)
        ->and($bill->payment_url)->toBe('https://pay.test/abc')
        ->and($bill->amount)->toBe(50000);

    $donation = $bill->donation;

    expect($donation->status)->toBe('pending')
        // المادة ١ تحرسُ هذا فريداً في المحرّك: فاتورةٌ واحدةٌ لا تُنتجُ تبرعين.
        ->and($donation->transaction_ref)->toBe($bill->bill_no);
});

it('marks the bill failed where shamcash refused it, and leaves the money alone', function () {
    Http::fake(['*' => Http::response(['result' => 1700, 'message' => 'EPay Custom Error'])]);

    $bill = startABill();

    expect($bill->status)->toBe(PaymentBill::FAILED)
        ->and($bill->payment_url)->toBeNull()
        ->and($bill->donation->status)->toBe('pending');
});

it('leaves the bill waiting where the answer never arrived, because it may have', function () {
    Http::fake(['*' => Http::response('<html>bad gateway</html>', 502)]);

    $bill = startABill();

    expect($bill->status)->toBe(PaymentBill::PENDING)
        ->and($bill->payment_url)->toBeNull();
});

it('leaves the bill waiting where shamcash says it already has it', function () {
    Http::fake(['*' => Http::response(['result' => 1704, 'message' => 'Bill No Already Exists'])]);

    $bill = startABill();

    expect($bill->status)->toBe(PaymentBill::PENDING);
});

it('verifies the donation when the bill comes back paid', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/abc']])]);
    $bill = startABill();

    app(ShamCashPayment::class)->settle($bill->bill_no, 4, 3580921);

    $bill->refresh();

    expect($bill->status)->toBe(PaymentBill::PAID)
        ->and($bill->tran_id)->toBe(3580921)
        ->and($bill->settled_at)->not->toBeNull()
        ->and($bill->donation->refresh()->status)->toBe('verified');
});

it('names nobody as the verifier, because nobody verified it', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => []])]);
    $bill = startABill();

    app(ShamCashPayment::class)->settle($bill->bill_no, 4, 3580921);

    expect($bill->donation->refresh()->verified_by)->toBeNull();
});

it('credits the same news once, however many times it arrives', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => []])]);
    $bill = startABill();

    app(ShamCashPayment::class)->settle($bill->bill_no, 4, 3580921);
    $first = $bill->donation->refresh()->verified_at;

    app(ShamCashPayment::class)->settle($bill->bill_no, 4, 3580921);
    app(ShamCashPayment::class)->settle($bill->bill_no, 4, 3580921);

    expect($bill->donation->refresh()->verified_at->eq($first))->toBeTrue()
        ->and(Donation::where('transaction_ref', $bill->bill_no)->count())->toBe(1);
});

it('expires a bill nobody paid, and refuses the claim behind it', function () {
    /*
     | T-390 — «معلّق» معناه «متبرعٌ يقولُ إنّه حوّل, فتحقّقوا». ومن فتحَ
     | صفحةَ الدفعِ ثمَّ أغلقَها لم يقلْ ذلك, فترْكُها معلّقةً عملٌ وهميٌّ
     | على أمينِ الصندوق يتراكمُ مع كلِّ متردّد.
     */
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => []])]);
    $bill = startABill();

    app(ShamCashPayment::class)->settle($bill->bill_no, 3, null);

    $bill->refresh();

    expect($bill->status)->toBe(PaymentBill::EXPIRED)
        ->and($bill->tran_id)->toBeNull()
        ->and($bill->donation->refresh()->status)->toBe('rejected')
        ->and($bill->donation->reject_reason)->toBe(__('sanabel.donation.shamcash_expired'))
        ->and($bill->donation->verified_by)->toBeNull();
});

it('refuses the claim once, however many times the news of the expiry arrives', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => []])]);
    $bill = startABill();

    app(ShamCashPayment::class)->settle($bill->bill_no, 3, null);
    $first = $bill->donation->refresh()->verified_at;

    app(ShamCashPayment::class)->settle($bill->bill_no, 3, null);

    expect($bill->donation->refresh()->verified_at->eq($first))->toBeTrue();
});

it('says nothing at all about a bill number it never opened', function () {
    expect(app(ShamCashPayment::class)->settle('SWA-NOTHINGHERE', 4, 1))->toBeNull();
});

it('lets the association name the accounts from the settings screen', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    Livewire\Livewire::actingAs(userWithRole('admin'))
        ->test(ManageSettings::class)
        ->assertSuccessful()
        ->fillForm([ShamCashPayment::TESTERS => [$this->user->id]])
        ->call('save');

    Setting::forgetLoaded();

    expect(Setting::value(ShamCashPayment::TESTERS))->toBe([$this->user->id]);
});
