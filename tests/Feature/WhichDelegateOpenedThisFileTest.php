<?php

use App\Filament\Resources\BeneficiaryResource\Pages\ListBeneficiaries;
use App\Models\Region;
use Filament\Facades\Filament;

/*
 | T-397 — «نحتاج يكون فلتر حسب المندوب القرية المنطقة», ١٠ ديسمبر.
 |
 | المنطقةُ كانتْ موجودة، والقريةُ موجودةٌ ولا تَظهرُ حتى تُختارَ المنطقةُ
 | فوقَها — فمن يعرفُ اسمَ القريةِ ولا يستحضرُ منطقتَها كانَ يراها غيرَ
 | موجودة. والمندوبُ لم يكنْ موجوداً أصلاً.
 */

beforeEach(function () {
    seedCore();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    $this->region = regionWithRates();
    $this->viewer = userWithRole('data_manager');
});

it('narrows the list to the files one delegate opened', function () {
    $first = userWithRole('delegate');
    $second = userWithRole('delegate');

    $his = publishedCase($this->region);
    $his->forceFill(['created_by' => $first->getKey()])->save();

    $hers = publishedCase($this->region);
    $hers->forceFill(['created_by' => $second->getKey()])->save();

    Livewire\Livewire::actingAs($this->viewer)
        ->test(ListBeneficiaries::class)
        ->assertCanSeeTableRecords([$his, $hers])
        ->filterTable('created_by', $first->getKey())
        ->assertCanSeeTableRecords([$his])
        ->assertCanNotSeeTableRecords([$hers]);
});

it('offers only the delegates who actually opened a file here', function () {
    $opened = userWithRole('delegate', ['name' => 'مندوب له ملف']);
    $idle = userWithRole('delegate', ['name' => 'مندوب بلا ملف']);

    publishedCase($this->region)->forceFill(['created_by' => $opened->getKey()])->save();

    $page = Livewire\Livewire::actingAs($this->viewer)->test(ListBeneficiaries::class);

    $options = $page->instance()->getTable()->getFilter('created_by')->getOptions();

    expect($options)->toHaveKey($opened->getKey())
        ->and($options)->not->toHaveKey($idle->getKey());
});

it('asks for a village without being told its area first', function () {
    $area = placeIn($this->region, 'area');
    $village = Region::create(['parent_id' => $area->getKey(), 'name_ar' => 'قرية بعينها', 'type' => 'village', 'is_active' => true]);
    $elsewhere = Region::create(['parent_id' => $area->getKey(), 'name_ar' => 'قرية أخرى', 'type' => 'village', 'is_active' => true]);

    $here = publishedCase($this->region);
    $here->forceFill(['region_id' => $village->getKey()])->save();

    $there = publishedCase($this->region);
    $there->forceFill(['region_id' => $elsewhere->getKey()])->save();

    Livewire\Livewire::actingAs($this->viewer)
        ->test(ListBeneficiaries::class)
        // لا منطقة: القريةُ وحدَها.
        ->filterTable('place', ['area_id' => null, 'region_id' => $village->getKey()])
        ->assertCanSeeTableRecords([$here])
        ->assertCanNotSeeTableRecords([$there]);
});
