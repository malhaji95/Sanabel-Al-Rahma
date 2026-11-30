<?php

/*
 | T-330 — «بعد إجراء الاستبيان كامل وعند الضغط على اعتماد المندوب تظهر هذه
 | الصفحة», 30 November, with a photograph of the error page.
 |
 | The cause was not the study and not the data. T-305 requires every hand to
 | answer, before it decides anything on a file, whether it has a tie to the
 | family. A delegate who had not answered yet pressed the sign-off, the guard
 | refused in plain Arabic — and nothing caught it, so the sentence meant for
 | the delegate was rendered as a crash.
 |
 | Eight decision buttons shared the fault. These tests hold the screen to
 | what the guards were written for: a refusal is read, not a dead end.
 */

use App\Filament\Resources\BeneficiaryResource\Pages\ViewBeneficiary;
use App\Services\CaseService;
use App\Services\ConflictOfInterest;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->delegate = userWithRole('delegate', ['region_id' => $this->region->id]);
    $this->supervisor = userWithRole('area_supervisor', ['region_id' => $this->region->id]);
    passTwoFactor();
});

it('tells the delegate to answer about the family instead of showing an error page', function () {
    $case = familyOf($this->region, attributes: ['status' => 'draft']);

    $this->actingAs($this->delegate);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    // The button is offered: the policy has no quarrel with this delegate.
    expect($this->delegate->can('verifyInField', $case))->toBeTrue();

    Livewire::test(ViewBeneficiary::class, ['record' => $case->getRouteKey()])
        ->callAction('verifyInField')
        ->assertNotified(__('sanabel.conflict.must_declare'));

    // And the file did not move on the back of a refused press.
    expect($case->refresh()->status)->toBe('draft')
        ->and($case->field_verified_by)->toBeNull();
});

it('says it in the same way to a hand that declared a tie', function () {
    $case = familyOf($this->region, attributes: ['status' => 'draft']);

    app(ConflictOfInterest::class)->declare($case, $this->delegate, true, 'other_kin', 'ابن عمي.');

    $this->actingAs($this->delegate);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewBeneficiary::class, ['record' => $case->refresh()->getRouteKey()])
        ->callAction('verifyInField')
        ->assertNotified();

    expect($case->refresh()->status)->toBe('draft');
});

it('still lets the sign-off through once the question is answered', function () {
    // T-74 — the other gate in front of this button: a file does not leave
    // the draft without the family's own consent on the privacy policy.
    $case = familyOf($this->region, attributes: [
        'status' => 'draft',
        'privacy_policy_seen' => true,
        'privacy_consent' => true,
    ]);
    declaresNoTie($this->delegate, $case);

    $this->actingAs($this->delegate);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewBeneficiary::class, ['record' => $case->getRouteKey()])
        ->callAction('verifyInField')
        ->assertNotified(__('sanabel.actions.verified_in_field'));

    expect($case->refresh()->status)->toBe('verified')
        ->and($case->field_verified_by)->toBe($this->delegate->id);
});

it('refuses the endorsement in words too, not in a crash', function () {
    $case = familyOf($this->region, attributes: [
        'status' => 'draft',
        'privacy_policy_seen' => true,
        'privacy_consent' => true,
    ]);
    declaresNoTie($this->delegate, $case);
    app(CaseService::class)->verifyInField($case, $this->delegate);

    // The supervisor has not answered about this family yet.
    $this->actingAs($this->supervisor);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewBeneficiary::class, ['record' => $case->refresh()->getRouteKey()])
        ->callAction('endorse')
        ->assertNotified(__('sanabel.conflict.must_declare'));

    expect($case->refresh()->status)->toBe('verified');
});

/*
 | The same button has a second gate in front of it, and it failed the same
 | way. A delegate may well have answered the conflict question and still be
 | met with the error page, because the family's consent on the privacy
 | policy was missing from the study. Both now read as sentences.
 */
it('names the missing consent rather than failing silently', function () {
    $case = familyOf($this->region, attributes: [
        'status' => 'draft',
        'privacy_policy_seen' => false,
        'privacy_consent' => false,
    ]);
    declaresNoTie($this->delegate, $case);

    $this->actingAs($this->delegate);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewBeneficiary::class, ['record' => $case->getRouteKey()])
        ->callAction('verifyInField')
        ->assertNotified(__('sanabel.beneficiary.privacy_consent_required'));

    expect($case->refresh()->status)->toBe('draft');
});
