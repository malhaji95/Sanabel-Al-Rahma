<?php

use App\Filament\Resources\ExchangeRateResource;
use App\Filament\Resources\FeeRuleResource;
use App\Filament\Resources\FeeRuleResource\Pages\CreateFeeRule;
use App\Models\ExchangeRate;
use App\Models\FeeRule;
use App\Services\TransferCost;

/*
 | T-346 — «نرجو دراسة بناء مكون مركزي للرسوم واسعار الصرف يخدم جميع
 | المسارات، بدلا من معالجته داخل كل مسار بصورة مستقلة», 3 December.
 |
 | The ambassador document's clause 13 earns points on «صافي أصل التبرع بعد
 | الاسترداد دون الرسوم، بسعر صرف مثبت للتأكيد». Neither the fee nor the rate
 | existed anywhere in this system, which is why that clause could not be
 | built — and nor could the same clause in any path that follows it.
 */

beforeEach(function () {
    seedCore();
    $this->money = app(TransferCost::class);
});

it('reads the rate that was in force on the day, not the latest one', function () {
    ExchangeRate::create(['currency' => 'USD', 'rate_to_base' => 12000, 'effective_from' => '2026-01-01']);
    ExchangeRate::create(['currency' => 'USD', 'rate_to_base' => 15000, 'effective_from' => '2026-06-01']);

    /*
     | A donation confirmed in March keeps March's rate when somebody opens it
     | in June. This is «بسعر صرف مثبت للتأكيد»: an ambassador's points do not
     | move because a bank's board changed.
     */
    expect($this->money->rate('USD', '2026-03-15'))->toBe(12000)
        ->and($this->money->rate('USD', '2026-07-01'))->toBe(15000);
});

it('says it does not know, rather than guessing, before any rate was approved', function () {
    ExchangeRate::create(['currency' => 'USD', 'rate_to_base' => 12000, 'effective_from' => '2026-06-01']);

    // Null and not zero, and not today's rate: a figure converted at a rate
    // nobody approved is worse than a screen that says it cannot show one yet.
    expect($this->money->rate('USD', '2026-01-01'))->toBeNull()
        ->and($this->money->toBase(100, 'USD', '2026-01-01'))->toBeNull();
});

it('treats the base currency as worth itself', function () {
    $base = (string) config('sanabel.currency');

    // So a path holding an amount need not ask whether it is foreign first.
    expect($this->money->rate($base, '2026-01-01'))->toBe(1)
        ->and($this->money->toBase(50000, $base))->toBe(50000);
});

it('takes the percentage and the flat part from the gross, once', function () {
    FeeRule::create([
        'channel' => 'sham_cash',
        'percent_bp' => 150,      // 1.5%
        'fixed_amount' => 2000,
        'effective_from' => '2026-01-01',
    ]);

    // 1,000,000 × 1.5% = 15,000, plus 2,000 flat.
    expect($this->money->fee(1000000, 'sham_cash', '2026-02-01'))->toBe(17000)
        ->and($this->money->net(1000000, 'sham_cash', '2026-02-01'))->toBe(983000);
});

it('charges nothing for a channel the association has not priced', function () {
    // The honest reading of silence: nobody told us this channel costs anything.
    expect($this->money->fee(1000000, 'by_hand'))->toBe(0)
        ->and($this->money->net(1000000, 'by_hand'))->toBe(1000000);
});

it('never lets a fee exceed what arrived', function () {
    FeeRule::create([
        'channel' => 'wrong',
        'percent_bp' => 0,
        'fixed_amount' => 999999,
        'effective_from' => '2026-01-01',
    ]);

    // Whatever the table says, the association cannot receive less than nothing.
    expect($this->money->fee(1000, 'wrong', '2026-02-01'))->toBe(1000)
        ->and($this->money->net(1000, 'wrong', '2026-02-01'))->toBe(0);
});

it('keeps every figure a whole number', function () {
    FeeRule::create(['channel' => 'odd', 'percent_bp' => 333, 'fixed_amount' => 0, 'effective_from' => '2026-01-01']);
    ExchangeRate::create(['currency' => 'USD', 'rate_to_base' => 12345, 'effective_from' => '2026-01-01']);

    // Rule 9 — money is an integer in the smallest unit, and so is anything
    // multiplied by it. Nothing here returns a float.
    expect($this->money->fee(1001, 'odd', '2026-02-01'))->toBeInt()
        ->and($this->money->toBase(7, 'USD', '2026-02-01'))->toBeInt()
        ->and($this->money->toBase(7, 'USD', '2026-02-01'))->toBe(86415);
});

it('puts both tables behind the key that opens every reference screen', function () {
    $admin = userWithRole('admin');          // holds edit_config
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    foreach (['exchange-rates', 'fee-rules'] as $screen) {
        // `admin` carries a second factor (T-38); the screen is behind it.
        $this->actingAs($admin);
        passTwoFactor();
        $this->get("/admin/{$screen}")->assertOk();

    }

    /*
     | Asserted on the resource rather than on the response: Filament sends an
     | account that may not open a screen back to the dashboard, so a redirect
     | would be a weaker claim than «this account cannot open it».
     */
    $this->actingAs($delegate);

    expect(ExchangeRateResource::canAccess())->toBeFalse()
        ->and(FeeRuleResource::canAccess())->toBeFalse();
});

it('writes the percentage the association typed as basis points', function () {
    $this->actingAs(userWithRole('admin'));

    Livewire\Livewire::test(CreateFeeRule::class)
        ->fillForm([
            'channel' => 'sham_cash',
            'percent_bp' => '1.5',
            'fixed_amount' => 2000,
            'effective_from' => '2026-01-01',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    // Typed as 1.5, stored as 150: no float ever reaches the column.
    expect(FeeRule::where('channel', 'sham_cash')->value('percent_bp'))->toBe(150);
});
