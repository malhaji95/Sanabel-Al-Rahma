<?php

use App\Filament\Resources\BreakGlassGrantResource\Pages\CreateBreakGlassGrant;
use App\Models\AppNotification;
use App\Models\BreakGlassGrant;
use App\Models\Setting;
use Livewire\Livewire;

/*
 | T-418 — two gaps the phase-two audit found in emergency access (13 December).
 |
 |   · A grantor could open the glass for their own account. Emergency access
 |     granted by the person who wanted it is what the two-hand rule in the
 |     phase-two text is for.
 |   · Nobody was told the glass had been broken. Each use was written down,
 |     but the opening itself raised no alert.
 */

beforeEach(function () {
    seedCore();

    Setting::put('break_glass_roles', ['executive_director']);
    Setting::put('security_alert_roles', ['oversight_director']);
    Setting::forgetLoaded();

    $this->director = userWithRole('executive_director');
    $this->officer = userWithRole('case_officer');
    $this->overseer = userWithRole('oversight_director');
});

function glassFor(int $userId, int $grantedBy): BreakGlassGrant
{
    return BreakGlassGrant::create([
        'user_id' => $userId,
        'permission_key' => 'approve_disbursement',
        'reason_ar' => 'صرف عاجل لأسرة بلا مأوى',
        'granted_by' => $grantedBy,
        'starts_at' => now(),
        'expires_at' => now()->addHours(2),
    ]);
}

it('refuses a grant to the grantor\'s own account', function () {
    expect(fn () => glassFor($this->director->id, $this->director->id))
        ->toThrow(RuntimeException::class, __('sanabel.break_glass.self_grant'));

    expect(BreakGlassGrant::count())->toBe(0);
});

it('still lets a grantor open it for somebody else', function () {
    glassFor($this->officer->id, $this->director->id);

    expect(BreakGlassGrant::count())->toBe(1);
});

it('does not offer the grantor their own account on the screen', function () {
    $this->actingAs($this->director);

    $options = Livewire::test(CreateBreakGlassGrant::class)
        ->instance()
        ->form
        ->getComponent('data.user_id')
        ->getOptions();

    expect($options)->not->toHaveKey($this->director->id)
        ->toHaveKey($this->officer->id);
})->skip(fn () => ! method_exists(\Filament\Forms\Form::class, 'getComponent'), 'form introspection unavailable');

it('tells the named desk when the glass is opened', function () {
    // Creating the accounts above is itself a watched write and already
    // reached the overseer; only what follows is about the glass.
    AppNotification::query()->delete();

    glassFor($this->officer->id, $this->director->id);

    expect(AppNotification::where('recipient_id', $this->overseer->id)
        ->where('template_key', 'security_alert')->count())->toBeGreaterThan(0);
});

it('tells it again when the glass is closed early', function () {
    $grant = glassFor($this->officer->id, $this->director->id);

    AppNotification::query()->delete();

    $grant->forceFill(['revoked_at' => now(), 'revoked_by' => $this->director->id])->save();

    expect(AppNotification::where('recipient_id', $this->overseer->id)
        ->where('template_key', 'security_alert')->count())->toBeGreaterThan(0);
});

it('still lets a self-grant opened before the rule be closed early', function () {
    // T-422 — written as it would have been before T-418 refused it.
    $old = new BreakGlassGrant([
        'user_id' => $this->director->id,
        'permission_key' => 'approve_disbursement',
        'reason_ar' => 'منحة قديمة',
        'granted_by' => $this->director->id,
        'starts_at' => now()->subHour(),
        'expires_at' => now()->addHour(),
    ]);
    $old->saveQuietly();

    $old->update(['revoked_at' => now(), 'revoked_by' => $this->overseer->id]);

    expect($old->fresh()->revoked_at)->not->toBeNull();
});
