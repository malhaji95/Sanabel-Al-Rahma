<?php

/*
 | T-331 — «عند الضغط على رجوع من متصفح الجوال يرجعه كصفحة وليس كرجوع
 | والمعلومات كلها تنحذف … لازم عند الانتقال من مراحل يكون في حفظ بشكل دائم
 | بين المراحل ولو كمسودة», 30 November.
 |
 | Eleven steps, all of them in the browser's memory. The delegate is in the
 | family's house, far from the office, and the back button threw the visit
 | away.
 */

use App\Filament\Resources\BeneficiaryResource\Pages\CreateBeneficiary;
use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Filament\Resources\BeneficiaryResource\Pages\ListBeneficiaries;
use App\Models\Beneficiary;
use App\Models\Region;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->village = placeIn($this->region, 'village');
    $this->delegate = userWithRole('delegate', ['region_id' => $this->village->id]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs($this->delegate);
});

function firstStepOf(Region $locality): array
{
    return [
        'first_name' => 'سميرة',
        'father_name' => 'خالد',
        'family_name' => 'الحمد',
        'national_id_encrypted' => '11223344556',
        'gender' => 'female',
        'birth_date' => now()->subYears(41)->toDateString(),
        'marital_status' => 'married',
        // A file that is not single names the spouse (T-152, T-187).
        'spouse_name_ar' => 'خالد',
        'spouse_national_id_encrypted' => '66554433221',
        'region_area_id' => $locality->parent_id,
        'region_id' => $locality->id,
        'support_type' => array_key_first(__('sanabel.masked.need_type')),
        ...gatesAnsweredNo(),
    ];
}

it('writes the file the moment the first step is behind the delegate', function () {
    expect(Beneficiary::withoutGlobalScopes()->count())->toBe(0);

    Livewire::test(CreateBeneficiary::class)
        ->fillForm(firstStepOf($this->village))
        ->goToNextWizardStep()
        ->assertHasNoFormErrors();

    $case = Beneficiary::withoutGlobalScopes()->latest('id')->first();

    expect($case)->not->toBeNull()
        ->and($case->first_name)->toBe('سميرة')
        ->and($case->status)->toBe('draft')
        // The marker and the resume point are one column.
        ->and($case->draft_step)->toBe(2)
        ->and($case->isIncompleteDraft())->toBeTrue();
});

it('keeps what the next step says, without asking for the steps after it', function () {
    $case = familyOf($this->village, attributes: ['status' => 'draft']);
    $case->forceFill(['draft_step' => 2])->save();

    Livewire::test(EditBeneficiary::class, ['record' => $case->getRouteKey()])
        // Reopened where the delegate stopped, not back at the first page.
        ->assertWizardCurrentStep(2)
        ->fillForm(['quarter_ar' => 'حي المنشية'])
        ->goToNextWizardStep()
        ->assertHasNoFormErrors();

    expect($case->refresh()->quarter_ar)->toBe('حي المنشية')
        ->and($case->draft_step)->toBe(3);
});

it('stops calling it half-filled once the delegate presses save', function () {
    $case = familyOf($this->village, attributes: ['status' => 'draft']);
    $case->forceFill(['draft_step' => 4])->save();

    Livewire::test(EditBeneficiary::class, ['record' => $case->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($case->refresh()->draft_step)->toBeNull()
        ->and($case->isIncompleteDraft())->toBeFalse();
});

it('leaves a finished file alone, and never marks it half-filled', function () {
    $case = familyOf($this->village, attributes: ['status' => 'draft']);

    expect($case->draft_step)->toBeNull();

    Livewire::test(EditBeneficiary::class, ['record' => $case->getRouteKey()])
        ->fillForm(['quarter_ar' => 'حي الكرك'])
        ->goToNextWizardStep()
        ->assertHasNoFormErrors();

    // Walking the wizard of a finished file saves nothing behind the user's
    // back, and above all does not put the file back among the unfinished.
    expect($case->refresh()->draft_step)->toBeNull();
});

it('shows which drafts are still being filled, and lets them be listed alone', function () {
    $unfinished = familyOf($this->village, attributes: ['status' => 'draft']);
    $unfinished->forceFill(['draft_step' => 5])->save();

    $finished = familyOf($this->village, attributes: ['status' => 'draft']);

    Livewire::test(ListBeneficiaries::class)
        ->assertCanSeeTableRecords([$unfinished, $finished])
        /*
         | Under the status badge, not in a column of its own: T-132 holds
         | this list to six columns so that it fits the page.
         */
        ->assertSee(__('sanabel.beneficiary.stopped_at_step', ['step' => 5]))
        // The delegate narrowing the list to the visit they were pulled away from.
        ->filterTable('draft_step', true)
        ->assertCanSeeTableRecords([$unfinished])
        ->assertCanNotSeeTableRecords([$finished]);
});
