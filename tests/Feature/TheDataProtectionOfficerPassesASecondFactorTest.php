<?php

use App\Filament\Pages\TwoFactor;
use App\Filament\Resources\AuditLogResource;
use App\Models\User;
use Filament\Facades\Filament;

/*
 | T-472 — 15 December, item 2: «نعم، يتم فرض التحقق بخطوتين على حساب مسؤول
 | حماية البيانات». He reads the audit log and the exceptions, the screens
 | that hold everybody's footprints, and now clears a second factor first.
 */

beforeEach(function () {
    seedCore();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('sends the data protection officer to the code page before the audit log, and lets him through once cleared', function () {
    $officer = userWithRole('data_protection_officer');

    expect(User::TWO_FACTOR_ROLES)->toContain('data_protection_officer')
        ->and($officer->requiresTwoFactor())->toBeTrue();

    $this->actingAs($officer)
        ->get(AuditLogResource::getUrl('index'))
        ->assertRedirect(TwoFactor::getUrl(panel: 'admin'));

    // The code page itself opens to him, to enrol.
    $this->actingAs($officer)->get(TwoFactor::getUrl(panel: 'admin'))->assertSuccessful();

    passTwoFactor();

    $this->actingAs($officer)->get(AuditLogResource::getUrl('index'))->assertSuccessful();
})->group('IAM-01');
