<?php

/*
 | T-332 — «بدي كمان اضيف خيار نسخ رقم محفظة شام كاش مباشر», 2 December.
 |
 | شام كاش gives a wallet two identifiers: the long one the app reads and the
 | code carries, and a sixteen-digit account number a person types into a
 | transfer by hand. The screens had only the first, and a donor at a counter
 | has no code to photograph — so both are shown, and both copy on a tap.
 */

use App\Models\Donor;
use App\Models\Setting;
use App\Services\TransferRouting;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
});

it('carries both identifiers to the screen', function () {
    Setting::put('platform_wallet', [
        'number' => 'c3906d41f04bae9836527f2533b9fb18',
        'holder' => 'مؤسسة سنابل الوفاء الخيرية',
        'account' => '7446799024046558',
    ]);

    $wallet = app(TransferRouting::class)->wallet();

    expect($wallet['wallet'])->toBe('c3906d41f04bae9836527f2533b9fb18')
        ->and($wallet['account'])->toBe('7446799024046558')
        ->and($wallet['holder'])->toBe('مؤسسة سنابل الوفاء الخيرية');
});

it('leaves the account out rather than showing an empty line', function () {
    Setting::put('platform_wallet', [
        'number' => 'c3906d41f04bae9836527f2533b9fb18',
        'holder' => null,
        'account' => '',
    ]);

    expect(app(TransferRouting::class)->wallet()['account'])->toBeNull();
});

it('still says nothing at all until a wallet is entered', function () {
    Setting::put('platform_wallet', ['number' => null, 'holder' => null, 'account' => '7446799024046558']);

    // An account with no wallet is not a destination: the screens say so.
    expect(app(TransferRouting::class)->wallet())->toBeNull();
});

it('draws both numbers, each with its own copy button', function () {
    Setting::put('platform_wallet', [
        'number' => 'c3906d41f04bae9836527f2533b9fb18',
        'holder' => 'مؤسسة سنابل الوفاء الخيرية',
        'account' => '7446799024046558',
    ]);

    $html = (string) view('components.transfer-wallet', [
        'wallet' => app(TransferRouting::class)->wallet(),
    ])->render();

    expect($html)->toContain('c3906d41f04bae9836527f2533b9fb18')
        ->toContain('7446799024046558')
        ->toContain(__('sanabel.transfer.account'))
        /*
         | One button per number. Counted on «تم النسخ» and on the clipboard
         | call, not on «نسخ» — which is a substring of the first and would
         | count twice per button.
         */
        ->and(substr_count($html, __('sanabel.transfer.copied')))->toBe(2)
        ->and(substr_count($html, 'clipboard'))->toBe(2);
});

it('draws one copy button when the association has only the wallet', function () {
    Setting::put('platform_wallet', [
        'number' => 'c3906d41f04bae9836527f2533b9fb18',
        'holder' => null,
    ]);

    $html = (string) view('components.transfer-wallet', [
        'wallet' => app(TransferRouting::class)->wallet(),
    ])->render();

    expect($html)->not->toContain(__('sanabel.transfer.account'))
        ->and(substr_count($html, 'clipboard'))->toBe(1);
});

it('draws the donor portal the same wallet it draws a visitor, code and all', function () {
    /*
     | T-394 — البوابةُ كانتْ ترسمُ المحفظةَ بيدِها: رقمٌ بلا رمزٍ ولا زرِّ نسخٍ
     | ولا رقمِ حساب. فالمتبرعُ الذي أنشأَ حساباً كانَ يرى أقلَّ ممّا يراه
     | زائرٌ لم يُسجّلْ أصلاً.
     |
     | وهي حالةُ الثلاثةِ بعينِها: المكوّنُ كُتِبَ وزِيدَ عليه ثلاثَ مرّات، وهذه
     | النسخةُ اليدويةُ بقيتْ حيثُ هي. فلا تُصلَحُ بنسخةٍ رابعة.
     */
    Setting::put('platform_wallet', [
        'number' => 'c3906d41f04bae9836527f2533b9fb18',
        'holder' => 'مؤسسة سنابل الوفاء الخيرية',
        'account' => '7446799024046558',
    ]);
    Setting::forgetLoaded();

    $user = userWithRole('donor');
    Donor::factory()->create(['user_id' => $user->id]);

    $page = Livewire::actingAs($user)->test(App\Livewire\DonorPortal::class);

    $page->assertSee('c3906d41f04bae9836527f2533b9fb18')
        ->assertSee('7446799024046558')
        ->assertSee(__('sanabel.transfer.copy'))
        ->assertSee(__('sanabel.transfer.qr_help'));
});
