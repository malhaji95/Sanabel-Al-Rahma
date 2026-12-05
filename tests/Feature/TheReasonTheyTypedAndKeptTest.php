<?php

use App\Filament\Resources\AmbassadorResource\Pages\ListAmbassadors;
use App\Models\Ambassador;
use Filament\Facades\Filament;

/*
 | T-372 — a reason that was asked for and thrown away.
 |
 | Found while building the ambassador's own page, which wanted to tell a
 | suspended ambassador why they had been stopped and found that nothing had
 | been stored.
 |
 | The panel's suspend action asks for the reason, requires it, and refuses
 | fewer than five letters. It then wrote it with update() — and only `status`
 | was fillable, so every other field fell out of the mass assignment without
 | a word. The screen said «تم الإيقاف» and meant it; the reason was gone, and
 | so was who stopped the account and when. The same silence swallowed
 | activation and closure.
 |
 | Mass assignment refuses quietly by design, which is what makes this worth a
 | test rather than a one-line fix: the next field added to one of these
 | actions will fall out the same way, and this file is what says so.
 */

beforeEach(function () {
    seedCore();
    passTwoFactor();

    $this->ambassador = Ambassador::create([
        'user_id' => userWithRole('donor')->getKey(),
        'charter_version' => 'v1',
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ]);

    // manage_campaigns is the key this register follows (T-363).
    $this->officer = userWithRole('executive_director');
    $this->actingAs($this->officer);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('keeps the reason the association typed when it stops an ambassador', function () {
    $this->ambassador->update(['status' => Ambassador::ACTIVE]);

    Livewire\Livewire::test(ListAmbassadors::class)
        ->callTableAction('suspend', $this->ambassador, [
            'suspend_reason_ar' => 'شارك الرابط في مجموعات لا تخصنا',
        ]);

    $stopped = $this->ambassador->refresh();

    expect($stopped->status)->toBe(Ambassador::SUSPENDED)
        ->and($stopped->suspend_reason_ar)->toBe('شارك الرابط في مجموعات لا تخصنا')
        ->and($stopped->suspended_by)->toBe($this->officer->getKey())
        ->and($stopped->suspended_at)->not->toBeNull();
});

it('records who let them back in, and clears the old reason', function () {
    $this->ambassador->update([
        'status' => Ambassador::SUSPENDED,
        'suspended_at' => now(),
        'suspended_by' => $this->officer->getKey(),
        'suspend_reason_ar' => 'سبب قديم',
    ]);

    Livewire\Livewire::test(ListAmbassadors::class)
        ->callTableAction('activate', $this->ambassador);

    $back = $this->ambassador->refresh();

    expect($back->status)->toBe(Ambassador::ACTIVE)
        ->and($back->activated_by)->toBe($this->officer->getKey())
        ->and($back->activated_at)->not->toBeNull()
        // A reason belongs to the stop it explains, not to the account.
        ->and($back->suspend_reason_ar)->toBeNull()
        ->and($back->suspended_at)->toBeNull()
        ->and($back->suspended_by)->toBeNull();
});

it('records who closed an ambassadorship, and when', function () {
    $this->ambassador->update(['status' => Ambassador::ACTIVE]);

    Livewire\Livewire::test(ListAmbassadors::class)
        ->callTableAction('close', $this->ambassador);

    $closed = $this->ambassador->refresh();

    expect($closed->status)->toBe(Ambassador::CLOSED)
        ->and($closed->closed_by)->toBe($this->officer->getKey())
        ->and($closed->closed_at)->not->toBeNull();
});

it('still refuses to let anything rewrite the link', function () {
    // T-363 — the code is printed on a card and handed to people. Widening
    // the fillable list must not have widened it to this.
    $was = $this->ambassador->code;

    $this->ambassador->update(['code' => 'REWRITTEN']);

    expect($this->ambassador->refresh()->code)->toBe($was);
});
