<?php

use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Models\Beneficiary;
use App\Services\FamilyNames;
use Filament\Facades\Filament;

/*
 | T-175 — «لازم يتم تعبئة المعلومات تباعًا, أي فقط الأب مطلوب الكنية والابن
 | ياخد كنية الأب, لكن بنفس الوقت يتم طلب كنية الزوجة التي هي الأم, لكن للابن
 | يتم تعبئة اسم الأم مباشر بعد تعبئة معلومات أمه وهكذا», 1 November.
 |
 | And its other half, T-176: «إذا كان المعال غير الابن والبنت نحتاج اسم الأب
 | والكنية».
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->officer = userWithRole('case_officer', ['region_id' => $this->region->id]);
    passTwoFactor();
    $this->actingAs($this->officer);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('reads a child’s two parents off the head’s own row', function () {
    // A household headed by a man: he is the father, the wife he named is
    // the mother.
    expect(FamilyNames::fatherFor('son', 'male', 'أحمد', 'سعاد'))->toBe('أحمد')
        ->and(FamilyNames::motherFor('son', 'male', 'أحمد', 'سعاد'))->toBe('سعاد')
        // And headed by a woman, the other way round.
        ->and(FamilyNames::fatherFor('daughter', 'female', 'سعاد', 'أحمد'))->toBe('أحمد')
        ->and(FamilyNames::motherFor('daughter', 'female', 'سعاد', 'أحمد'))->toBe('سعاد');
});

it('asks rather than guesses for everybody else', function () {
    // «إذا كان المعال غير الابن والبنت نحتاج اسم الأب والكنية» — a brother, a
    // mother, a wife and «أخرى» are nobody's child on this file.
    foreach (['brother', 'sister', 'mother', 'father', 'spouse', 'other', 'head'] as $relation) {
        expect(FamilyNames::inheritsFromHead($relation))->toBeFalse()
            ->and(FamilyNames::surnameFor($relation, 'الحلبي', 'male'))->toBeNull()
            ->and(FamilyNames::fatherFor($relation, 'male', 'أحمد', 'سعاد'))->toBeNull();
    }
});

it('guesses nothing from a head who has not said which parent they are', function () {
    expect(FamilyNames::fatherFor('son', null, 'أحمد', 'سعاد'))->toBeNull()
        ->and(FamilyNames::motherFor('son', null, 'أحمد', 'سعاد'))->toBeNull()
        // A spouse nobody has named yet is not an empty name on the row.
        ->and(FamilyNames::motherFor('son', 'male', 'أحمد', null))->toBeNull()
        ->and(FamilyNames::surnameFor('son', null, 'male'))->toBeNull();
});

it('saves a son with the file’s surname and both his parents, unasked', function () {
    $case = familyOf($this->region, adults: 1, children: 0, attributes: [
        'first_name' => 'أحمد',
        'family_name' => 'الحلبي',
        'gender' => 'male',
        'marital_status' => 'married',
        'spouse_name_ar' => 'سعاد',
        'birth_date' => '1985-01-01',
    ]);

    Livewire\Livewire::test(EditBeneficiary::class, ['record' => $case->getRouteKey()])
        ->fillForm([
            'members' => [memberRow([
                'name_ar' => 'بلال',
                'relation' => 'son',
                'gender' => 'male',
                'birth_year' => 2015,
                'person_class' => 'child',
                // Left blank on purpose: the screen locks these three boxes.
                'family_name_ar' => null,
                'father_name_ar' => null,
                'mother_name_ar' => null,
            ])],
            ...gatesAnsweredNo(),
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $son = Beneficiary::withoutGlobalScopes()->find($case->getKey())->members()->first();

    expect($son->family_name_ar)->toBe('الحلبي')
        ->and($son->father_name_ar)->toBe('أحمد')
        ->and($son->mother_name_ar)->toBe('سعاد');
});

it('keeps what was typed for a dependant who is nobody’s child here', function () {
    $case = familyOf($this->region, adults: 1, children: 0, attributes: [
        'first_name' => 'أحمد',
        'family_name' => 'الحلبي',
        'gender' => 'male',
        'marital_status' => 'married',
        'spouse_name_ar' => 'سعاد',
        'birth_date' => '1985-01-01',
    ]);

    Livewire\Livewire::test(EditBeneficiary::class, ['record' => $case->getRouteKey()])
        ->fillForm([
            'members' => [memberRow([
                'name_ar' => 'ياسر',
                'relation' => 'brother',
                'gender' => 'male',
                'birth_year' => 1988,
                'person_class' => 'adult',
                'family_name_ar' => 'الشامي',
                'father_name_ar' => 'سليم',
                'mother_name_ar' => 'هالة',
            ])],
            ...gatesAnsweredNo(),
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $brother = Beneficiary::withoutGlobalScopes()->find($case->getKey())->members()->first();

    expect($brother->family_name_ar)->toBe('الشامي')
        ->and($brother->father_name_ar)->toBe('سليم')
        ->and($brother->mother_name_ar)->toBe('هالة');
});

it('renames the children when the file is renamed', function () {
    $case = familyOf($this->region, adults: 1, children: 0, attributes: [
        'first_name' => 'أحمد',
        'family_name' => 'الحلبي',
        'gender' => 'male',
        'marital_status' => 'married',
        'spouse_name_ar' => 'سعاد',
        'birth_date' => '1985-01-01',
    ]);

    $page = Livewire\Livewire::test(EditBeneficiary::class, ['record' => $case->getRouteKey()])
        ->fillForm([
            'members' => [memberRow([
                'name_ar' => 'بلال',
                'relation' => 'son',
                'gender' => 'male',
                'birth_year' => 2015,
                'person_class' => 'child',
            ])],
            ...gatesAnsweredNo(),
        ])
        ->call('save');

    // A surname spelled wrong on the file was spelled wrong on every child.
    $page->fillForm(['family_name' => 'الحلبيّ', 'spouse_name_ar' => 'سعاد الحلو'])
        ->call('save')
        ->assertHasNoFormErrors();

    $son = Beneficiary::withoutGlobalScopes()->find($case->getKey())->members()->first();

    expect($son->family_name_ar)->toBe('الحلبيّ')
        ->and($son->mother_name_ar)->toBe('سعاد الحلو');
});

it('never publishes a dependant’s name, however many boxes now hold one', function () {
    $case = publishedCase($this->region, adults: 1, children: 1);

    $case->members()->first()->forceFill([
        'name_ar' => 'بلال',
        'family_name_ar' => 'الحلبي',
        'father_name_ar' => 'أحمد',
        'mother_name_ar' => 'سعاد',
    ])->save();

    expect(json_encode(maskedOf($case->fresh()), JSON_UNESCAPED_UNICODE))
        ->not->toContain('بلال')
        ->not->toContain('الحلبي')
        ->not->toContain('أحمد')
        ->not->toContain('سعاد');
});

it('gives a child the surname of their father, not of the woman who heads the file', function () {
    /*
     | T-402 — «الاولاد ياخذو كنيه صاحب الطلب حتى ولو كانت الام من كنية اخرى
     | يصير الاسم مختلف وهذا يعتبر خطا», ١١ ديسمبر.
     |
     | T-175 كتبَ «الابنُ يأخذُ كنيةَ الأب», وكتبتُها أنا على أنّ ربَّ الأسرةِ
     | هو الأب. وأكثرُ ملفاتِ هذه الجمعيةِ أرامل: الأمُّ تحملُ كنيةَ أهلِها
     | وأولادُها كنيةَ أبيهم. فكانتِ الطفلةُ تُعطى كنيةَ خالِها, والحقلُ
     | مُقفَلٌ في وجهِ من يُصحّحُه.
     */
    expect(FamilyNames::surnameFor('son', 'الحلبي', 'male'))->toBe('الحلبي')
        ->and(FamilyNames::surnameFor('daughter', 'الحلبي', 'female'))->toBeNull()
        // ولا تُخمَّنُ حيثُ لم يُجَبْ عن جنسِ ربِّ الأسرة.
        ->and(FamilyNames::surnameFor('son', 'الحلبي', null))->toBeNull();
});

it('leaves the surname to be written where it is not inherited', function () {
    expect(FamilyNames::surnameIsInherited('son', 'male'))->toBeTrue()
        ->and(FamilyNames::surnameIsInherited('son', 'female'))->toBeFalse()
        ->and(FamilyNames::surnameIsInherited('brother', 'male'))->toBeFalse();
});

it('keeps the father’s surname on a daughter in a file a widow heads', function () {
    /*
     | T-402 — الحالةُ التي أرسلتْها الجمعيةُ بصورتِها: «اسم الأب: محمد احمد
     | الفالوجي» و«الكنية: الحريري». الطفلةُ أُعطِيَتْ كنيةَ غيرِ أبيها, لأنّ
     | ربَّ الأسرةِ أمُّها.
     */
    $case = familyOf($this->region, adults: 1, children: 0, attributes: [
        'first_name' => 'سعاد',
        'family_name' => 'الحريري',
        'gender' => 'female',
        'marital_status' => 'widowed',
        'spouse_name_ar' => 'محمد',
        'birth_date' => '1985-01-01',
    ]);

    Livewire\Livewire::test(EditBeneficiary::class, ['record' => $case->getRouteKey()])
        ->fillForm([
            'members' => [memberRow([
                'name_ar' => 'سارة',
                'relation' => 'daughter',
                'gender' => 'female',
                'birth_year' => 2019,
                'person_class' => 'child',
                'family_name_ar' => 'الفالوجي',
            ])],
            ...gatesAnsweredNo(),
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $daughter = Beneficiary::withoutGlobalScopes()->find($case->getKey())->members()->first();

    expect($daughter->family_name_ar)->toBe('الفالوجي')
        // واسمُ الأبِّ ما يزالُ يُقرأُ من الملفِّ كما كان: الزوجُ الذي سُمّي.
        ->and($daughter->father_name_ar)->toBe('محمد')
        ->and($daughter->mother_name_ar)->toBe('سعاد');
});
