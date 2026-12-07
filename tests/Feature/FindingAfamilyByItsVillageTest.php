<?php

use App\Filament\Resources\BeneficiaryResource\Pages\ListBeneficiaries;
use App\Models\Region;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 | T-380 — «البحث، لازم، بالقرى», 7 December.
 |
 | The village was on the list as a column and in the filters as a two-step
 | select, and in the search box it was nowhere: the column was `sortable()`
 | and not `searchable()`, so typing a village name found nothing at all.
 |
 | A filter and a search are different motions. A filter narrows a list you
 | are already reading; a search finds the place you already have in mind,
 | and it is the first thing anybody reaches for. The column is also hidden
 | by default, which is exactly why the search had to carry it.
 */

beforeEach(function () {
    seedCore();
    passTwoFactor();

    // Two villages under one area. Built here rather than through
    // `placeIn()`, which caches one village per area and would hand back the
    // same place twice.
    $area = placeIn(regionWithRates(), 'area');

    $this->here = Region::create(['parent_id' => $area->id, 'type' => 'village', 'name_ar' => 'إزرع', 'is_active' => true]);
    $this->there = Region::create(['parent_id' => $area->id, 'type' => 'village', 'name_ar' => 'نوى', 'is_active' => true]);

    $this->inHere = publishedCase($this->here);
    $this->inThere = publishedCase($this->there);

    $this->officer = userWithRole('case_officer');
    $this->actingAs($this->officer);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('finds the families of a village by typing its name', function () {
    Livewire::actingAs($this->officer)
        ->test(ListBeneficiaries::class)
        ->searchTable('إزرع')
        ->assertCanSeeTableRecords([$this->inHere]);
});

it('leaves the other villages out of that answer', function () {
    Livewire::actingAs($this->officer)
        ->test(ListBeneficiaries::class)
        ->searchTable('إزرع')
        ->assertCanNotSeeTableRecords([$this->inThere]);
});

it('finds the other village by its own name', function () {
    // So the first test is not passing on an empty list.
    Livewire::actingAs($this->officer)
        ->test(ListBeneficiaries::class)
        ->searchTable('نوى')
        ->assertCanSeeTableRecords([$this->inThere])
        ->assertCanNotSeeTableRecords([$this->inHere]);
});

it('still finds a file by its number, which is what the box was for', function () {
    Livewire::actingAs($this->officer)
        ->test(ListBeneficiaries::class)
        ->searchTable($this->inHere->file_number)
        ->assertCanSeeTableRecords([$this->inHere])
        ->assertCanNotSeeTableRecords([$this->inThere]);
});
