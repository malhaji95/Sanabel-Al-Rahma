<?php

use App\Filament\Resources\BeneficiaryResource\Pages\ViewBeneficiary;
use App\Models\AuditLog;
use App\Services\AuditTrail;
use App\Services\DuplicateService;

use function Pest\Livewire\livewire;

/*
 | T-360 — «سجل التدقيق يشمل القراءة».
 |
 | Rule 4 wrote down every change to a family, to money, to a permission, and
 | said plainly that reads were not logged in phase one. This is the other
 | half the association asked for.
 |
 | Most of it was already here, and that is worth stating rather than
 | re-building: a search by national number has been logged since the
 | coordination desk was written, and a restricted governance document records
 | every ask including the refusals. Two things were not logged at all —
 | opening a family's own file in full, and a read that was refused — and
 | under all of it, the columns that make a record of a read worth keeping.
 |
 | A read logged as «somebody looked» answers nothing. «Who, from where, how
 | many in how long, and were they turned away» is what gets asked the day a
 | family's details turn up somewhere they should not have.
 */

beforeEach(function () {
    // Before anything writes a row: the id belongs to the act, and the rows
    // this fixture writes are part of the same act as the ones a test does.
    AuditLog::forgetRequestId();

    seedCore();

    $this->region = regionWithRates();
    $this->family = familyOf($this->region);
    $this->director = userWithRole('executive_director');
});

it('writes down who opened a family file in full', function () {
    $this->actingAs($this->director);

    livewire(ViewBeneficiary::class, ['record' => $this->family->getKey()])
        ->assertSuccessful();

    $row = AuditLog::where('action', 'read')->sole();

    expect($row->actor_id)->toBe($this->director->getKey())
        ->and($row->entity_id)->toBe($this->family->getKey())
        ->and($row->after_json['file_number'])->toBe($this->family->file_number)
        ->and($row->result)->toBe('allowed');
});

it('writes it down whichever door they came through', function () {
    // A record that depends on which screen somebody used is not a record.
    $this->actingAs($this->director, 'sanctum')
        ->getJson('/api/cases/'.$this->family->getKey())
        ->assertOk();

    expect(AuditLog::where('action', 'read')->count())->toBe(1);
});

it('writes down a read that was refused', function () {
    // The line worth reading. A read by the right person tells you nothing
    // later; a refused one tells you something.
    /*
     | A donor, and not a delegate of the next village: the region scope
     | hides a family from that delegate outright, so the route answers 404
     | before any policy is asked — which is the better answer, because 403
     | would confirm the file exists.
     |
     | What is held here is the other case: an account that can see the row
     | and may not read it.
     */
    $elsewhere = userWithRole('donor');

    $this->actingAs($elsewhere, 'sanctum')
        ->getJson('/api/cases/'.$this->family->getKey())
        ->assertForbidden();

    $row = AuditLog::where('action', 'read')->sole();

    expect($row->result)->toBe('refused')
        ->and($row->actor_id)->toBe($elsewhere->getKey())
        ->and($row->reason_ar)->not->toBeEmpty();
});

it('says where every row came from, including the ones written before this', function () {
    $this->actingAs($this->director, 'sanctum')
        ->getJson('/api/cases/'.$this->family->getKey())
        ->assertOk();

    $row = AuditLog::latest('id')->first();

    // Filled by the model and not by the caller, so no path in the
    // application can write a row without them.
    expect($row->ip)->not->toBeNull()
        ->and($row->request_id)->not->toBeNull();
});

it('joins the rows of one act with one id', function () {
    $this->actingAs($this->director);

    $this->family->update(['town_ar' => 'حي المنشية']);
    AuditTrail::read($this->family, $this->director);

    $ids = AuditLog::whereIn('action', ['read', 'updated'])->pluck('request_id')->unique();

    // Two hundred reads from one address in one hour is the signal, and this
    // is what lets anyone count them as acts rather than as rows.
    expect($ids)->toHaveCount(1);
});

it('marks the lines an auditor is looking for', function () {
    $this->actingAs($this->director);

    AuditTrail::read($this->family, $this->director);
    $this->family->update(['town_ar' => 'حي الكاشف']);

    expect(AuditLog::where('action', 'read')->sole()->risk)->toBe('high')
        ->and(AuditLog::where('action', 'updated')->latest('id')->first()->risk)->toBe('normal');
});

it('marks the search by national number as one of them', function () {
    // Already logged since the coordination desk was built; what is new is
    // that it is now findable among the lines that matter.
    $this->actingAs($this->director);

    app(DuplicateService::class)->coordinationLookup('99999999999', $this->director);

    $row = AuditLog::where('action', 'read_by_national_id')->sole();

    expect($row->risk)->toBe('high')
        ->and($row->after_json['found'])->toBeFalse();
});

it('never writes the number that was searched for', function () {
    $this->actingAs($this->director);

    $number = '12345678901';
    app(DuplicateService::class)->coordinationLookup($number, $this->director);

    // Rule 10, which none of this relaxes.
    expect(AuditLog::all()->toJson())->not->toContain($number);
});

it('marks break glass and the legal hold as high risk too', function () {
    expect(AuditLog::HIGH_RISK_ACTIONS)
        ->toContain('break_glass_used')
        ->toContain('legal_hold_placed')
        ->toContain('legal_hold_released')
        ->toContain('anonymised');
});

it('stays append-only', function () {
    $this->actingAs($this->director);

    AuditTrail::read($this->family, $this->director);
    $row = AuditLog::where('action', 'read')->sole();

    // The new columns changed nothing about what this table is.
    expect(fn () => $row->update(['risk' => 'normal']))->toThrow(RuntimeException::class);
});
