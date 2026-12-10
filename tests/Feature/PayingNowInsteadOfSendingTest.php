<?php

use App\Livewire\GeneralDonation;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\PaymentBill;
use App\Models\Setting;
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\Features;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
 | T-386 — زرُّ «ادفع الآن» على صفحةِ التبرع.
 |
 | والمحروسُ هنا شيئان. الأوّلُ أنّ الزرَّ لا يُرى إلّا حيثُ أُذِنَ له: بوابةٌ
 | مغلقةٌ وقائمةُ حساباتٍ فوقَها، فالتجربةُ تجري على خادمٍ حيٍّ دونَ أن يراها
 | متبرعٌ حقيقي. والثاني أنّ الفاتورةَ تُفتَحُ عندَ الضغطِ لا عندَ فتحِ الصفحة:
 | عمرُها عشرُ دقائق، وفتحُها مبكّراً يعني أن تموتَ تحتَ يدِ المتبرع.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();

    config()->set('sanabel.shamcash', [
        'base_url' => 'https://dev.example.test/services',
        'agent_key' => 'agent-of-the-test',
        'secret_key' => base64_encode(str_repeat('k', 32)),
    ]);

    $this->user = userWithRole('donor');
    $this->donor = Donor::factory()->create(['user_id' => $this->user->id]);
});

function openPaymentTo(array $userIds = []): void
{
    Setting::put(Features::key('shamcash'), true);
    Setting::put(ShamCashPayment::TESTERS, $userIds);
    Setting::forgetLoaded();
}

it('draws no such button while the door is shut', function () {
    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->assertViewHas('shamCashOpen', false)
        ->assertDontSee(__('sanabel.donation.shamcash_pay'));
});

it('draws it for an account the association named, and for no other', function () {
    openPaymentTo([$this->user->id]);

    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->assertViewHas('shamCashOpen', true)
        ->assertSee(__('sanabel.donation.shamcash_pay'));

    $other = userWithRole('donor');
    Donor::factory()->create(['user_id' => $other->id]);

    Livewire::actingAs($other)
        ->test(GeneralDonation::class)
        ->assertViewHas('shamCashOpen', false);
});

it('opens no bill at all until the button is pressed', function () {
    openPaymentTo();

    Http::fake();

    Livewire::actingAs($this->user)->test(GeneralDonation::class)->assertSuccessful();

    expect(PaymentBill::count())->toBe(0);
    Http::assertNothingSent();
});

it('sends the donor to the page shamcash gave, with the money recorded and waiting', function () {
    openPaymentTo();

    Http::fake(['*createBill' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/abc']])]);

    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->set('amount', 50000)
        ->call('payWithShamCash')
        ->assertRedirect('https://pay.test/abc');

    $bill = PaymentBill::firstOrFail();

    expect($bill->amount)->toBe(50000)
        ->and($bill->status)->toBe(PaymentBill::PENDING)
        ->and($bill->donation->donor_id)->toBe($this->donor->id)
        ->and($bill->donation->status)->toBe('pending')
        ->and($bill->donation->transaction_ref)->toBe($bill->bill_no);
});

it('asks for no transfer number, because the bank is the one who will say', function () {
    openPaymentTo();

    Http::fake(['*createBill' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/abc']])]);

    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->set('amount', 50000)
        ->set('transactionRef', '')
        ->call('payWithShamCash')
        ->assertHasNoErrors()
        ->assertRedirect('https://pay.test/abc');
});

it('refuses an amount nobody typed', function () {
    openPaymentTo();

    Http::fake();

    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->call('payWithShamCash')
        ->assertHasErrors(['amount'])
        ->assertNoRedirect();

    expect(PaymentBill::count())->toBe(0);
});

it('refuses the whole thing where the account was never named', function () {
    openPaymentTo([userWithRole('donor')->id]);

    Http::fake();

    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->set('amount', 50000)
        ->call('payWithShamCash')
        ->assertSet('error', __('sanabel.donation.shamcash_closed'))
        ->assertNoRedirect();

    expect(Donation::count())->toBe(0);
});

it('tells the donor plainly where shamcash would not open the page', function () {
    openPaymentTo();

    Http::fake(['*createBill' => Http::response(['result' => 1700, 'message' => 'EPay Custom Error'])]);

    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->set('amount', 50000)
        ->call('payWithShamCash')
        ->assertSet('error', __('sanabel.donation.shamcash_unavailable'))
        ->assertNoRedirect();

    expect(PaymentBill::firstOrFail()->status)->toBe(PaymentBill::FAILED);
});

it('carries the file the visitor opened, so the money is not general money', function () {
    openPaymentTo();

    $case = publishedCase($this->region);

    Http::fake(['*createBill' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/abc']])]);

    Livewire::actingAs($this->user)
        ->test(GeneralDonation::class)
        ->set('beneficiaryId', $case->getKey())
        ->set('amount', 50000)
        ->call('payWithShamCash')
        ->assertRedirect('https://pay.test/abc');

    expect(PaymentBill::firstOrFail()->donation->beneficiary_id)->toBe($case->getKey());
});

it('shows the returning donor a page that claims nothing about the payment', function () {
    openPaymentTo();

    $this->get(route('pay.shamcash.return'))
        ->assertOk()
        ->assertSee(__('sanabel.shamcash.returned_title'))
        ->assertSee(__('sanabel.shamcash.returned_body'));
});

it('keeps that page open though the gate is shut, for whoever is mid-payment', function () {
    /*
     | T-392 — ظهرَ في أوّلِ تجربةٍ حيّة. البوابةُ مغلقةٌ والمجرِّبُ دفعَ, فعادَ
     | ليقرأَ «هذا الباب مغلق» وهو لا يدري أوصلَ مالُه أم لا.
     |
     | وهو نفسُ المبدأِ الذي وُضِعَ لأجلِه بابُ الإشعارِ خارجَ المقطع: الإغلاقُ
     | يمنعُ فاتورةً جديدة, ولا يقطعُ طريقَ من خرجَ قبلَه.
     */
    Setting::put(Features::key('shamcash'), false);
    Setting::forgetLoaded();

    $this->get(route('pay.shamcash.return'))
        ->assertOk()
        ->assertSee(__('sanabel.shamcash.returned_title'));
});
