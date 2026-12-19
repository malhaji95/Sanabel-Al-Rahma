<?php

use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\OperationalReports;
use App\Filament\Resources\DonationResource;
use App\Filament\Resources\DonationResource\Pages\EditDonation;
use App\Livewire\DonorBasket;
use App\Livewire\DonorPortal;
use App\Livewire\GeneralDonation;
use App\Livewire\GiveAgift;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\FeeRule;
use App\Models\Fund;
use App\Models\GiftCard;
use App\Models\PaymentBill;
use App\Models\Setting;
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\AccountantStatement;
use App\Services\BasketService;
use App\Services\CoverageService;
use App\Services\DonationExtras;
use App\Services\DonationRefundService;
use App\Services\DonationService;
use App\Services\FundLedger;
use App\Services\ImpactIndicators;
use App\Services\TransferCost;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 | T-498 — the association, 19 December: «نحتاج إضافة خيارين مستقلين في واجهة
 | التبرع: ١- تحمّل أجور الدفع والتحويل … ٢- سهم في استدامة الخير … يكون
 | الخياران اختياريين وغير محددين مسبقًا، مع إظهار تفاصيل المبالغ وإجمالي الدفع
 | قبل تأكيد التبرع، وفصلها ماليًا ومحاسبيًا عن التبرع الأساسي».
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->treasurer = userWithRole('treasurer');
    Setting::put('platform_wallet', ['number' => '0999111222', 'holder' => 'سنابل الوفاء']);
});

/** Both options on, the channel's fee a fixed 500, the shares 250/500/1000. */
function extrasSwitchedOn(int $percentBp = 0, int $fixed = 500): void
{
    FeeRule::create(['channel' => 'sham_cash', 'percent_bp' => $percentBp, 'fixed_amount' => $fixed, 'effective_from' => now()->subYear()]);
    Setting::put(DonationExtras::FEE_SWITCH, true);
    Setting::put(DonationExtras::SUSTAIN_SWITCH, true);
    Setting::forgetLoaded();
}

/** A pending donation recorded with extras through the service. */
function donationWithExtras(string $ref, int $amount, int $fee, int $sustain, array $attributes = []): Donation
{
    return app(DonationService::class)->record(array_merge([
        'donor_id' => Donor::factory()->create()->id,
        'amount' => $amount,
        'fee_cover_amount' => $fee,
        'sustain_amount' => $sustain,
        'currency' => config('sanabel.currency'),
        'transaction_ref' => $ref,
    ], $attributes));
}

function extrasStatement(array $lines): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'stmt').'.csv';
    $handle = fopen($path, 'w');
    fputcsv($handle, ['رقم العملية', 'المبلغ', 'العملة', 'التاريخ']);

    foreach ($lines as $line) {
        fputcsv($handle, $line);
    }

    fclose($handle);

    return new UploadedFile($path, 'statement.csv', 'text/csv', null, true);
}

it('shows neither option and records no extra while both switches are off, as they are by default', function () {
    FeeRule::create(['channel' => 'sham_cash', 'percent_bp' => 0, 'fixed_amount' => 500, 'effective_from' => now()->subYear()]);

    Livewire::test(GeneralDonation::class)
        ->set('amount', 10_000)
        ->assertDontSee(__('sanabel.extras.fee_title'))
        ->assertDontSee(__('sanabel.extras.sustain_title'))
        ->assertDontSee(__('sanabel.extras.breakdown'))
        // A hand-made request ticking the boxes anyway adds nothing.
        ->set('coverFees', true)
        ->set('addSustain', true)
        ->set('sustainPick', '500')
        ->set('transactionRef', 'EXT-OFF-1')
        ->set('name', 'محمد جودة')
        ->call('record')
        ->assertHasNoErrors();

    $donation = Donation::where('transaction_ref', 'EXT-OFF-1')->sole();

    expect($donation->amount)->toBe(10_000)
        ->and($donation->fee_cover_amount)->toBe(0)
        ->and($donation->sustain_amount)->toBe(0)
        ->and($donation->totalPaid())->toBe(10_000);
});

it('offers both unticked, and records the donation, the fees and the share apart, with the breakdown before confirming', function () {
    extrasSwitchedOn();

    $page = Livewire::test(GeneralDonation::class)
        ->set('amount', 10_000)
        ->assertSee(__('sanabel.extras.fee_title'))
        ->assertSee(__('sanabel.extras.sustain_title'))
        ->assertSet('coverFees', false)
        ->assertSet('addSustain', false)
        // The shares appear once the box is ticked, and no percentage at all.
        ->assertDontSee('1,000')
        ->set('addSustain', true)
        ->assertSee('1,000')
        ->assertDontSee('%')
        ->set('sustainPick', '500')
        ->set('coverFees', true)
        ->assertSee(__('sanabel.extras.breakdown'))
        ->assertSee('11,000');

    $page->set('transactionRef', 'EXT-ON-1')
        ->set('name', 'محمد جودة')
        ->call('record')
        ->assertHasNoErrors();

    $donation = Donation::where('transaction_ref', 'EXT-ON-1')->sole();

    expect($donation->amount)->toBe(10_000)
        ->and($donation->fee_cover_amount)->toBe(500)
        ->and($donation->sustain_amount)->toBe(500)
        ->and($donation->totalPaid())->toBe(11_000);

    // And the boxes are unticked again for the next gift.
    $page->assertSet('coverFees', false)->assertSet('addSustain', false);
});

it('works the fee out from the channel’s rule, a percentage or a fixed sum, so the donation arrives whole', function () {
    $cost = app(TransferCost::class);

    FeeRule::create(['channel' => 'pct', 'percent_bp' => 150, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);
    FeeRule::create(['channel' => 'flat', 'percent_bp' => 0, 'fixed_amount' => 700, 'effective_from' => now()->subYear()]);
    FeeRule::create(['channel' => 'both', 'percent_bp' => 100, 'fixed_amount' => 500, 'effective_from' => now()->subYear()]);
    FeeRule::create(['channel' => 'free', 'percent_bp' => 0, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);

    // 1.5% grossed up: 100,000 × 150 ÷ 9,850, rounded up to the unit.
    expect($cost->cover(100_000, 'pct'))->toBe(1_523)
        ->and($cost->cover(100_000, 'flat'))->toBe(700)
        ->and($cost->cover(100_000, 'free'))->toBeNull()
        ->and($cost->cover(100_000, 'none'))->toBeNull();

    foreach (['pct', 'flat', 'both'] as $channel) {
        foreach ([1, 999, 10_000, 123_457] as $net) {
            $cover = $cost->cover($net, $channel);

            // What the channel takes from the whole leaves the donation whole.
            expect($cost->net($net + $cover, $channel))->toBeGreaterThanOrEqual($net);
        }
    }
});

it('hides the fee option where the chosen channel has no rule', function () {
    Setting::put(DonationExtras::FEE_SWITCH, true);
    Setting::put(DonationExtras::FEE_CHANNEL, 'bank');
    Setting::forgetLoaded();

    FeeRule::create(['channel' => 'sham_cash', 'percent_bp' => 0, 'fixed_amount' => 500, 'effective_from' => now()->subYear()]);

    expect(app(DonationExtras::class)->feeOffered())->toBeFalse();

    Livewire::test(GeneralDonation::class)
        ->set('amount', 10_000)
        ->assertDontSee(__('sanabel.extras.fee_title'));

    FeeRule::create(['channel' => 'bank', 'percent_bp' => 200, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);

    expect(app(DonationExtras::class)->feeOffered())->toBeTrue()
        ->and(app(DonationExtras::class)->feeCover(9_800))->toBe(200);
});

it('takes a share the donor types only while the association allows it, and only a share it offered', function () {
    extrasSwitchedOn();
    $extras = app(DonationExtras::class);

    expect($extras->resolve(10_000, false, true, 'other', '700'))
        ->toBe(['fee_cover_amount' => 0, 'sustain_amount' => 700]);

    // A figure nobody offered is refused, not quietly kept.
    expect(fn () => $extras->resolve(10_000, false, true, '333', null))->toThrow(ValidationException::class);

    Setting::put(DonationExtras::SUSTAIN_FREE, false);
    Setting::forgetLoaded();

    expect(fn () => $extras->resolve(10_000, false, true, 'other', '700'))->toThrow(ValidationException::class);
});

it('opens the شام كاش bill for the total the donor pays', function () {
    config()->set('sanabel.shamcash', [
        'base_url' => 'https://dev.example.test/services',
        'agent_key' => 'agent-of-the-test',
        'secret_key' => base64_encode(str_repeat('k', 32)),
    ]);
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/abc']])]);

    $bill = app(ShamCashPayment::class)->start(
        ['donor_id' => Donor::factory()->create()->id, 'amount' => 10_000, 'fee_cover_amount' => 300, 'sustain_amount' => 500],
        'https://us.test/shamcash/callback',
        'https://us.test/pay/shamcash/return',
    );

    expect($bill->amount)->toBe(10_800)
        ->and($bill->donation->amount)->toBe(10_000);

    expect(PaymentBill::count())->toBe(1);
});

it('matches a statement line against the total paid, not the donation alone', function () {
    donationWithExtras('EXT-STM-1', 10_000, 300, 500);
    donationWithExtras('EXT-STM-2', 10_000, 300, 500);

    $import = app(AccountantStatement::class)->stage(extrasStatement([
        ['EXT-STM-1', '10800', 'SYP', '2026-12-19'],
        ['EXT-STM-2', '10000', 'SYP', '2026-12-19'],
    ]), userWithRole('finance'));

    expect($import->rows()->orderBy('row_no')->pluck('outcome', 'row_no')->all())
        ->toBe([1 => 'ready', 2 => 'amount_mismatch']);
});

it('keeps the extras out of the donation’s fund, zakat above all, as lines of their own in the operational fund', function () {
    $ledger = app(FundLedger::class);
    $operational = Fund::byKey(Fund::OPERATIONAL);
    $zakat = Fund::byKey(Fund::ZAKAT);

    $donation = donationWithExtras('EXT-LED-1', 10_000, 300, 500, ['fund_id' => $zakat->id]);
    app(DonationService::class)->verify($donation, $this->treasurer->id);

    expect($ledger->balance($zakat))->toBe(10_000)
        ->and($ledger->balance($operational))->toBe(800);

    $lines = collect($ledger->for($operational))->pluck('amount', 'kind')->all();

    expect($lines)->toBe(['sustain' => 500, 'fee_cover' => 300]);

    // A correction undoes the whole transfer, extras and all.
    $this->travel(1)->minute();
    $reversal = app(DonationService::class)->reverse($donation->fresh(), $this->treasurer->id, 'حوالة مكرّرة.');

    expect($reversal->fee_cover_amount)->toBe(300)
        ->and($reversal->sustain_amount)->toBe(500)
        ->and($ledger->balance($zakat))->toBe(0)
        ->and($ledger->balance($operational))->toBe(0);
});

it('credits the campaign, the impact report and the ambassador’s net with the donation alone', function () {
    extrasSwitchedOn();

    $campaign = Campaign::create([
        'beneficiary_id' => publishedCase($this->region)->getKey(),
        'title_ar' => 'حملة التدفئة',
        'body_ar' => 'مازوت لعشرين أسرة',
        'goal_amount' => 100_000,
        'currency' => config('sanabel.currency'),
        'wallet_encrypted' => '0922222222',
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
        'status' => 'active',
        'is_published' => true,
    ]);

    Livewire::test(GeneralDonation::class)
        ->set('campaignId', $campaign->id)
        ->set('amount', 40_000)
        ->set('coverFees', true)
        ->set('addSustain', true)
        ->set('sustainPick', '1000')
        ->set('transactionRef', 'EXT-CMP-1')
        ->set('name', 'محمد جودة')
        ->call('record')
        ->assertHasNoErrors();

    $donation = Donation::where('transaction_ref', 'EXT-CMP-1')->sole();
    app(DonationService::class)->verify($donation, $this->treasurer->id);

    expect($donation->fresh()->totalPaid())->toBe(41_500)
        ->and($campaign->fresh()->collectedAmount())->toBe(40_000)
        ->and(app(ImpactIndicators::class)->donationsReceived()['amount'])->toBe(40_000)
        // `heldAmount` is what an ambassador's A and every money total read.
        ->and((int) Donation::query()->whereKey($donation->id)->sum(Donation::heldAmount()))->toBe(40_000);
});

it('covers a family’s month with the donation alone', function () {
    extrasSwitchedOn();
    $case = publishedCase($this->region);
    $coverage = app(CoverageService::class);
    $month = $coverage->fundableMonth($case);
    $before = $coverage->remainingNeed($case, month: $month);

    Livewire::test(GeneralDonation::class)
        ->set('beneficiaryId', $case->id)
        ->set('amount', 5_000)
        ->set('coverFees', true)
        ->set('addSustain', true)
        ->set('sustainPick', '1000')
        ->set('transactionRef', 'EXT-FAM-1')
        ->set('name', 'محمد جودة')
        ->call('record')
        ->assertHasNoErrors();

    $donation = Donation::where('transaction_ref', 'EXT-FAM-1')->sole();
    app(DonationService::class)->verify($donation, $this->treasurer->id);

    expect((int) $donation->allocations()->sum('amount'))->toBe(5_000)
        ->and($coverage->remainingNeed($case->fresh(), month: $month))->toBe($before - 5_000);
});

it('carries the options on the basket and on the gift page', function () {
    extrasSwitchedOn();
    $user = userWithRole('donor');
    $donor = Donor::factory()->create(['user_id' => $user->id]);
    $case = publishedCase($this->region);

    $basket = app(BasketService::class)->openFor($donor);
    app(BasketService::class)->addItem($basket, $case, 5_000, app(CoverageService::class)->fundableMonth($case));
    app(BasketService::class)->reserve($basket);

    Livewire::actingAs($user)
        ->test(DonorBasket::class)
        ->assertSee(__('sanabel.extras.fee_title'))
        ->set('coverFees', true)
        ->set('transactionRef', 'EXT-BSK-1')
        ->call('recordTransfer')
        ->assertHasNoErrors();

    $fromBasket = Donation::where('transaction_ref', 'EXT-BSK-1')->sole();

    expect($fromBasket->amount)->toBe(5_000)
        ->and($fromBasket->fee_cover_amount)->toBe(500)
        ->and($fromBasket->sustain_amount)->toBe(0);

    Livewire::actingAs($user)
        ->test(GiveAgift::class)
        ->set('cards', [[
            'kind' => 'general', 'campaign_id' => null,
            'gift_card_id' => GiftCard::factory()->create()->id,
            'giver_name_ar' => 'أبو محمد', 'recipient_name_ar' => 'أم خالد',
            'recipient_country_code' => '+963', 'recipient_phone' => '0912345678',
            'amount' => 1_000, 'show_amount' => true, 'schedule' => false, 'send_at' => null,
        ]])
        ->set('addSustain', true)
        ->set('sustainPick', '250')
        ->set('transactionRef', 'EXT-GFT-1')
        ->call('record')
        ->assertHasNoErrors();

    $gift = Donation::where('transaction_ref', 'EXT-GFT-1')->sole();

    expect($gift->amount)->toBe(1_000)
        ->and($gift->sustain_amount)->toBe(250)
        ->and($gift->fee_cover_amount)->toBe(0);
});

it('gives back the donation alone by default, and the extras stay where they went', function () {
    FeeRule::create(['channel' => 'bank', 'percent_bp' => 0, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);
    $refunds = app(DonationRefundService::class);

    $donation = donationWithExtras('EXT-REF-1', 10_000, 300, 500);
    app(DonationService::class)->verify($donation, $this->treasurer->id);

    expect($refunds->unspent($donation->fresh()))->toBe(10_000);

    expect(fn () => $refunds->prepare($donation->fresh(), userWithRole('finance'), [
        'reason' => 'wrong_amount', 'requested_on' => now()->toDateString(),
        'gross' => 10_800, 'channel' => 'bank', 'wallet' => '0933000000',
    ]))->toThrow(RuntimeException::class, __('sanabel.refund.refused.over_unspent'));

    $refund = $refunds->prepare($donation->fresh(), userWithRole('finance'), [
        'reason' => 'wrong_amount', 'requested_on' => now()->toDateString(),
        'gross' => 10_000, 'channel' => 'bank', 'wallet' => '0933000000',
    ]);
    $refunds->approve($refund, userWithRole('executive_director'));
    $refunds->execute($refund->fresh(), userWithRole('treasurer'), 'EXT-BACK-1', transferProof());

    $reversal = $refund->fresh()->reversal;

    expect($reversal->amount)->toBe(10_000)
        ->and($reversal->fee_cover_amount)->toBe(0)
        ->and($reversal->sustain_amount)->toBe(0)
        ->and($donation->fresh()->status)->toBe('reversed')
        ->and(app(FundLedger::class)->balance(Fund::byKey(Fund::OPERATIONAL)))->toBe(800);
});

it('prints the three parts and the total on the receipt', function () {
    $donation = donationWithExtras('EXT-RCP-1', 10_000, 300, 500);

    $this->get(route('donation.receipt', ['token' => $donation->receipt_token]))
        ->assertOk()
        ->assertSee(__('sanabel.donation_receipt.donation_part'))
        ->assertSee(__('sanabel.donation_receipt.fee_cover'))
        ->assertSee(__('sanabel.donation_receipt.sustain'))
        ->assertSee('10,800');

    $plain = donationWithExtras('EXT-RCP-2', 10_000, 0, 0);

    $this->get(route('donation.receipt', ['token' => $plain->receipt_token]))
        ->assertOk()
        ->assertSee(__('sanabel.donation_receipt.amount'))
        ->assertDontSee(__('sanabel.donation_receipt.fee_cover'));
});

it('refuses a negative extra, at the service and in the database', function () {
    expect(fn () => donationWithExtras('EXT-NEG-1', 10_000, -1, 0))->toThrow(InvalidArgumentException::class);

    $donation = donationWithExtras('EXT-NEG-2', 10_000, 0, 0);

    expect(fn () => DB::table('donations')->where('id', $donation->id)->update(['sustain_amount' => -5]))
        ->toThrow(QueryException::class);
});

it('saves the switches, the channel, the shares and the texts from the settings screen', function () {
    FeeRule::create(['channel' => 'bank', 'percent_bp' => 100, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    Livewire::actingAs(userWithRole('admin'))
        ->test(ManageSettings::class)
        ->set('data.'.DonationExtras::FEE_SWITCH, true)
        ->set('data.'.DonationExtras::SUSTAIN_SWITCH, true)
        ->set('data.'.DonationExtras::FEE_CHANNEL, 'bank')
        ->set('data.'.DonationExtras::SUSTAIN_AMOUNTS, ['100', '200', 'x', '200'])
        ->set('data.'.DonationExtras::TEXTS['sustain_title'], '  سهم الخير  ')
        ->call('save')
        ->assertHasNoErrors();

    Setting::forgetLoaded();
    $extras = app(DonationExtras::class);

    expect(Setting::value(DonationExtras::FEE_SWITCH))->toBeTrue()
        ->and(DonationExtras::channel())->toBe('bank')
        ->and($extras->sustainAmounts())->toBe([100, 200])
        ->and($extras->texts()['sustain_title'])->toBe('سهم الخير')
        ->and($extras->texts()['fee_title'])->toBe(__('sanabel.extras.fee_title'));
});

it('refuses a share typed beyond the ceiling the settings screen sets', function () {
    extrasSwitchedOn();
    $extras = app(DonationExtras::class);

    // Nineteen digits would turn the total paid into a float.
    expect(fn () => $extras->resolve(10_000, false, true, 'other', (string) PHP_INT_MAX))->toThrow(ValidationException::class);

    Livewire::test(GeneralDonation::class)
        ->set('amount', 10_000)
        ->set('addSustain', true)
        ->set('sustainPick', 'other')
        ->set('sustainOther', (string) PHP_INT_MAX)
        ->assertOk()
        ->set('transactionRef', 'EXT-HUGE-SHARE')
        ->set('name', 'محمد جودة')
        ->call('record')
        ->assertHasErrors('sustainOther');

    expect(Donation::where('transaction_ref', 'EXT-HUGE-SHARE')->exists())->toBeFalse();

    // The ceiling is the association's, from «خيارات واجهة التبرع».
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    Livewire::actingAs(userWithRole('admin'))
        ->test(ManageSettings::class)
        ->set('data.'.DonationExtras::SUSTAIN_MAX, 1_000)
        ->call('save')
        ->assertHasNoErrors();

    Setting::forgetLoaded();

    expect($extras->sustainMax())->toBe(1_000)
        ->and($extras->resolve(10_000, false, true, 'other', '1000')['sustain_amount'])->toBe(1_000)
        ->and(fn () => $extras->resolve(10_000, false, true, 'other', '1001'))->toThrow(ValidationException::class);
});

it('refuses a donation amount beyond the ceiling on the donation forms', function () {
    Livewire::test(GeneralDonation::class)
        ->set('amount', PHP_INT_MAX)
        ->assertOk()
        ->set('transactionRef', 'EXT-HUGE-AMOUNT')
        ->set('name', 'محمد جودة')
        ->call('record')
        ->assertHasErrors(['amount' => 'max']);

    expect(Donation::where('transaction_ref', 'EXT-HUGE-AMOUNT')->exists())->toBeFalse();

    $user = userWithRole('donor');
    Donor::factory()->create(['user_id' => $user->id]);

    Livewire::actingAs($user)
        ->test(DonorPortal::class)
        ->set('generalAmount', Donation::maxAmount() + 1)
        ->set('generalRef', 'EXT-HUGE-PORTAL')
        ->call('recordGeneral')
        ->assertHasErrors(['generalAmount' => 'max']);

    expect(Donation::where('transaction_ref', 'EXT-HUGE-PORTAL')->exists())->toBeFalse();
});

it('lets a pending donation’s extras be lowered, so the statement line then matches the total paid', function () {
    $donation = donationWithExtras('EXT-EDIT-1', 10_000, 300, 500);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs($this->treasurer);

    // Only 10,200 arrived: the donor covered no fee and gave a share of 200.
    Livewire::test(EditDonation::class, ['record' => $donation->getKey()])
        ->fillForm(['fee_cover_amount' => 0, 'sustain_amount' => 200])
        ->call('save')
        ->assertHasNoFormErrors();

    $donation->refresh();

    expect($donation->amount)->toBe(10_000)
        ->and($donation->fee_cover_amount)->toBe(0)
        ->and($donation->sustain_amount)->toBe(200)
        ->and($donation->totalPaid())->toBe(10_200);

    $import = app(AccountantStatement::class)->stage(extrasStatement([
        ['EXT-EDIT-1', (string) $donation->totalPaid(), 'SYP', '2026-12-19'],
    ]), userWithRole('finance'));

    expect($import->rows()->sole()->outcome)->toBe('ready');

    // A negative extra is refused on the form too.
    Livewire::test(EditDonation::class, ['record' => $donation->getKey()])
        ->fillForm(['sustain_amount' => -1])
        ->call('save')
        ->assertHasFormErrors(['sustain_amount']);

    // Verified, the row opens no edit at all (rule 5).
    app(DonationService::class)->verify($donation->refresh(), $this->treasurer->id);

    $this->get(DonationResource::getUrl('edit', ['record' => $donation]))->assertForbidden();
});

it('closes the edit screen and the model on a reversed donation, so its extras keep their lines in the operational fund', function () {
    $ledger = app(FundLedger::class);
    $operational = Fund::byKey(Fund::OPERATIONAL);

    $donation = donationWithExtras('EXT-REV-EDIT', 10_000, 300, 500);
    app(DonationService::class)->verify($donation, $this->treasurer->id);
    app(DonationService::class)->reverse($donation->refresh(), $this->treasurer->id, 'حوالة مكرّرة.');

    $donation->refresh();
    expect($donation->status)->toBe('reversed')
        ->and($ledger->balance($operational))->toBe(0);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs($this->treasurer);

    expect($this->treasurer->can('update', $donation))->toBeFalse();
    $this->get(DonationResource::getUrl('edit', ['record' => $donation]))->assertForbidden();

    // Nor through the model: zeroing the extras would leave the reversal's
    // negative lines alone in the fund.
    expect(fn () => $donation->forceFill(['fee_cover_amount' => 0, 'sustain_amount' => 0])->save())
        ->toThrow(RuntimeException::class);

    expect($donation->fresh()->fee_cover_amount)->toBe(300)
        ->and($donation->fresh()->sustain_amount)->toBe(500)
        ->and($ledger->balance($operational))->toBe(0);
});

it('refuses cleanly a fee cover past the column’s bound, from a rule near 100% or a huge fixed fee', function () {
    // 99.99%: a donation at the ceiling would need a cover of some 10^16.
    extrasSwitchedOn(9_999, 0);
    $extras = app(DonationExtras::class);

    expect($extras->feeOffered())->toBeTrue()
        ->and($extras->feeCover(1))->toBe(9_999);

    expect(fn () => $extras->resolve(Donation::maxAmount(), true, false, null, null))
        ->toThrow(ValidationException::class, __('sanabel.extras.amount_too_large', ['max' => number_format(Donation::maxAmount())]));

    Livewire::test(GeneralDonation::class)
        ->set('amount', Donation::maxAmount())
        ->set('coverFees', true)
        ->assertOk()
        ->set('transactionRef', 'EXT-HUGE-FEE')
        ->set('name', 'محمد جودة')
        ->call('record')
        ->assertHasErrors(['coverFees'])
        ->assertSee(__('sanabel.extras.amount_too_large', ['max' => number_format(Donation::maxAmount())]));

    expect(Donation::where('transaction_ref', 'EXT-HUGE-FEE')->exists())->toBeFalse();

    // A fixed fee whose × 10000 would pass 64 bits is refused, not overflowed.
    FeeRule::create(['channel' => 'huge', 'percent_bp' => 0, 'fixed_amount' => intdiv(PHP_INT_MAX, 1000), 'effective_from' => now()->subYear()]);

    expect(fn () => app(TransferCost::class)->cover(10_000, 'huge'))->toThrow(ValidationException::class);
});

it('reports the shares and the fee covers apart from «المحصّل», net of reversals', function () {
    $admin = userWithRole('admin');
    $this->actingAs($admin);

    $kept = donationWithExtras('EXT-REP-1', 10_000, 300, 500);
    app(DonationService::class)->verify($kept, $admin->id);

    $undone = donationWithExtras('EXT-REP-2', 20_000, 400, 1_000);
    app(DonationService::class)->verify($undone, $admin->id);
    app(DonationService::class)->reverse($undone->refresh(), $admin->id, 'خطأ في الإدخال');

    $plain = donationWithExtras('EXT-REP-3', 5_000, 0, 0);
    app(DonationService::class)->verify($plain, $admin->id);

    $page = new OperationalReports;
    $page->month = now()->startOfMonth()->toDateString();
    $money = $page->getReport()['money'];

    expect($money['collected'])->toBe(15_000)
        ->and($money['sustain'])->toBe(500)
        ->and($money['fee_cover'])->toBe(300);
});
