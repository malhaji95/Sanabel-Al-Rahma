<?php

use App\Livewire\AddToBasket;
use App\Models\Donor;

/*
 | T-382 ثمَّ T-396 — «خلي المدير يقدر يتبرع وين المشكلة؟», ١٠ ديسمبر.
 |
 | في الثامنِ من ديسمبر قالَ صندوقُ العطاءِ لحسابٍ لا يحملُ صفَّ متبرعٍ «هذا
 | الحساب ليس حساب متبرع», فبنيتُ له تنبيهاً يدلُّ على طريقٍ بدلَ أن يكونَ
 | طريقاً مسدوداً.
 |
 | وكانَ الصوابُ أن أسألَ لماذا يُردُّ أصلاً. ولا سببَ: الحسابُ الوحيدُ الذي
 | لا يجوزُ أن يُعطيَ هو حسابُ الأسرة (T-220), وما عداه موظّفٌ أو مديرٌ أو
 | حسابٌ بلا دورٍ — وكلُّهم ناسٌ قد يتبرعون. فصارَ صفُّ المتبرعِ يُفتَحُ عندَ
 | أوّلِ عطاءٍ باسمِ الحسابِ نفسِه, فيُقيَّدُ العطاءُ لصاحبِه ويجدُه في
 | «تبرعاتي».
 |
 | وسقطَ التنبيهُ لأنّ الحالةَ التي بُنِيَ لها لم تعدْ موجودة.
 */

beforeEach(function () {
    seedCore();
    $this->case = publishedCase(regionWithRates());
});

/** صندوقُ العطاءِ كما يراه هذا الحساب, بعدَ الضغطِ على «إضافة». */
function theBoxFor($user, string $file)
{
    // موقَّعٌ قبلَ بناءِ المكوّن: توقيعٌ متأخّرٌ يتركُ الصندوقَ مبنيّاً لأحدٍ آخر.
    return Livewire\Livewire::actingAs($user)
        ->test(AddToBasket::class, ['fileNumber' => $file, 'remaining' => 50_000])
        ->set('amount', 100)
        ->call('add');
}

it('opens a basket for an account that never had a donor record', function () {
    $staff = userWithRole('admin');

    theBoxFor($staff, $this->case->file_number)->assertSet('added', true);

    expect($staff->fresh()->donor)->not->toBeNull();
});

it('writes that record under the account name, not a name typed by hand', function () {
    $staff = userWithRole('admin', ['name' => 'محمد الحاجي']);

    theBoxFor($staff, $this->case->file_number);

    expect($staff->fresh()->donor->name_ar)->toBe('محمد الحاجي')
        ->and($staff->fresh()->donor->user_id)->toBe($staff->getKey());
});

it('opens one record however many times the account gives', function () {
    $staff = userWithRole('admin');

    theBoxFor($staff, $this->case->file_number);
    theBoxFor($staff, $this->case->file_number);

    expect(Donor::where('user_id', $staff->getKey())->count())->toBe(1);
});

it('still refuses a household outright, which is the one account that may not give', function () {
    // T-220 — «حساب عيلة وبدها تتبرع؟ هاد الخيار مرفوض وغير ممكن».
    $family = userWithRole('beneficiary');
    $this->case->forceFill(['user_id' => $family->getKey()])->save();

    theBoxFor($family, $this->case->file_number)
        ->assertSet('added', false)
        ->assertSee(__('sanabel.public.family_may_not_give'));

    expect($family->fresh()->donor)->toBeNull();
});

it('leaves a real donor’s basket exactly as it was', function () {
    $donor = userWithRole('donor');
    Donor::create(['user_id' => $donor->getKey(), 'name_ar' => 'متبرع', 'email' => 'd@example.test']);

    theBoxFor($donor, $this->case->file_number)->assertSet('added', true);

    expect(Donor::where('user_id', $donor->getKey())->count())->toBe(1);
});
